#ifdef HAVE_CONFIG_H
#  include <config.h>
#endif

#include "php.h"
#include "zend_exceptions.h"
#include "ext/spl/spl_exceptions.h"

#include <stddef.h>
#include <string.h>
#include <time.h>

#include <openssl/err.h>
#include <openssl/rand.h>

#include "quic.h"

#define PSR_HTTP_QUIC_DATAGRAMS_PER_PROCESS 64
#define PSR_HTTP_QUIC_CONNECTION_ID_LENGTH 8
#define PSR_HTTP_QUIC_NO_VERDICT "There is no certificate chain waiting for a verdict; call verdict() only after pendingCertificates() returned one."

typedef struct {
    const char *key;
    zend_long minimum;
    zend_long maximum;
} psr_http_quic_parameter;

static const psr_http_quic_parameter psr_http_quic_parameters[] = {
    {"maxIdleTimeout", 0, (zend_long) (NGTCP2_MAX_VARINT / NGTCP2_MILLISECONDS)},
    {"initialMaxData", 0, (zend_long) NGTCP2_MAX_VARINT},
    {"initialMaxStreamDataBidiLocal", 0, (zend_long) NGTCP2_MAX_VARINT},
    {"initialMaxStreamDataBidiRemote", 0, (zend_long) NGTCP2_MAX_VARINT},
    {"initialMaxStreamDataUni", 0, (zend_long) NGTCP2_MAX_VARINT},
    {"initialMaxStreamsBidi", 0, (zend_long) 1 << 60},
    {"initialMaxStreamsUni", 0, (zend_long) 1 << 60},
    {"ackDelayExponent", 0, 20},
    {"maxAckDelay", 0, (1 << 14) - 1},
    {"activeConnectionIdLimit", 2, 8},
};

zend_class_entry *psr_http_quic_connection_ce;

static zend_object_handlers psr_http_quic_connection_handlers;

static inline psr_http_quic_connection *psr_http_quic_from(zend_object *object)
{
    return (psr_http_quic_connection *) ((char *) object - offsetof(psr_http_quic_connection, std));
}

#define PSR_HTTP_QUIC_THIS() psr_http_quic_from(Z_OBJ_P(ZEND_THIS))

ngtcp2_tstamp psr_http_quic_now(void)
{
    struct timespec now;

    clock_gettime(CLOCK_MONOTONIC, &now);

    return (ngtcp2_tstamp) now.tv_sec * NGTCP2_SECONDS + (ngtcp2_tstamp) now.tv_nsec;
}

static zend_string *psr_http_quic_string(const char *text)
{
    return zend_string_init(text, strlen(text), false);
}

bool psr_http_quic_record(psr_http_quic_connection *connection, psr_http_quic_failure failure)
{
    if (connection->failed) {
        if (failure.reason != NULL) {
            zend_string_release(failure.reason);
        }

        return false;
    }

    connection->failed = true;
    connection->failure = failure;

    return true;
}

bool psr_http_quic_rethrow(psr_http_quic_connection *connection)
{
    if (!connection->failed) {
        return false;
    }

    psr_http_quic_throw(&connection->failure);

    return true;
}

void psr_http_quic_fail(psr_http_quic_connection *connection, psr_http_quic_failure failure)
{
    psr_http_quic_record(connection, failure);
    psr_http_quic_rethrow(connection);
}

void psr_http_quic_send_close(psr_http_quic_connection *connection, const ngtcp2_ccerr *ccerr)
{
    uint8_t buffer[NGTCP2_MAX_PMTUD_UDP_PAYLOAD_SIZE];
    ngtcp2_path_storage path;
    ngtcp2_pkt_info info;

    ngtcp2_path_storage_zero(&path);

    ngtcp2_ssize written = ngtcp2_conn_write_connection_close(connection->conn, &path.path, &info, buffer, sizeof(buffer), ccerr, psr_http_quic_now());

    if (written > 0) {
        psr_http_quic_socket_send(connection, buffer, (size_t) written);
    }
}

static void psr_http_quic_engine_error(psr_http_quic_connection *connection, int error)
{
    if (connection->failed) {
        if (connection->pending_alert != 0 && error != NGTCP2_ERR_DRAINING && error != NGTCP2_ERR_CLOSING && error != NGTCP2_ERR_DROP_CONN && error != NGTCP2_ERR_IDLE_CLOSE) {
            ngtcp2_ccerr ccerr;

            ngtcp2_ccerr_default(&ccerr);
            ngtcp2_ccerr_set_tls_alert(&ccerr, connection->pending_alert, NULL, 0);
            psr_http_quic_send_close(connection, &ccerr);
        }

        connection->pending_alert = 0;

        return;
    }

    if (error != NGTCP2_ERR_DRAINING && error != NGTCP2_ERR_CLOSING && error != NGTCP2_ERR_DROP_CONN && error != NGTCP2_ERR_IDLE_CLOSE) {
        ngtcp2_ccerr ccerr;

        ngtcp2_ccerr_default(&ccerr);

        if (error == NGTCP2_ERR_CRYPTO) {
            ngtcp2_ccerr_set_tls_alert(&ccerr, ngtcp2_conn_get_tls_alert2(connection->conn), NULL, 0);
        } else {
            ngtcp2_ccerr_set_liberr(&ccerr, error, NULL, 0);
        }

        psr_http_quic_send_close(connection, &ccerr);
    }

    psr_http_quic_record(connection, (psr_http_quic_failure) {
        .event = PSR_HTTP_QUIC_PROTOCOL,
        .error = (zend_long) ngtcp2_err_infer_quic_transport_error_code(error),
        .has_error = true,
        .reason = psr_http_quic_string(ngtcp2_strerror(error)),
    });
}

void psr_http_quic_flush(psr_http_quic_connection *connection)
{
    if (connection->failed) {
        return;
    }

    uint8_t buffer[NGTCP2_MAX_PMTUD_UDP_PAYLOAD_SIZE];
    ngtcp2_tstamp now = psr_http_quic_now();
    size_t limit = MIN(sizeof(buffer), ngtcp2_conn_get_max_tx_udp_payload_size2(connection->conn));

    for (;;) {
        ngtcp2_path_storage path;
        ngtcp2_pkt_info info;

        ngtcp2_path_storage_zero(&path);

        ngtcp2_ssize written = ngtcp2_conn_write_pkt(connection->conn, &path.path, &info, buffer, limit, now);

        if (written < 0) {
            psr_http_quic_engine_error(connection, (int) written);

            return;
        }

        if (written == 0) {
            break;
        }

        psr_http_quic_socket_send(connection, buffer, (size_t) written);
    }

    ngtcp2_conn_update_pkt_tx_time(connection->conn, now);
}

static ngtcp2_path psr_http_quic_path(psr_http_quic_connection *connection)
{
    ngtcp2_path path = {
        .local = {.addr = (ngtcp2_sockaddr *) &connection->local, .addrlen = connection->local_length},
        .remote = {.addr = (ngtcp2_sockaddr *) &connection->remote, .addrlen = connection->remote_length},
        .user_data = NULL,
    };

    return path;
}

static void psr_http_quic_receive(psr_http_quic_connection *connection, const uint8_t *data, size_t length)
{
    connection->answered = true;

    if (connection->failed) {
        return;
    }

    ngtcp2_path path = psr_http_quic_path(connection);
    int read = ngtcp2_conn_read_pkt(connection->conn, &path, NULL, data, length, psr_http_quic_now());

    if (read != 0) {
        psr_http_quic_engine_error(connection, read);
    }
}

static int psr_http_quic_resume(psr_http_quic_connection *connection)
{
    connection->resuming = true;

    int resumed = ngtcp2_conn_continue_handshake(connection->conn, psr_http_quic_now());

    connection->resuming = false;
    connection->paused = false;

    return resumed;
}

static void psr_http_quic_rand(uint8_t *destination, size_t length, const ngtcp2_rand_ctx *context)
{
    (void) context;

    if (RAND_bytes(destination, (int) length) != 1) {
        memset(destination, 0, length);
    }
}

static int psr_http_quic_new_connection_id(ngtcp2_conn *conn, ngtcp2_cid *cid, ngtcp2_stateless_reset_token *token, size_t length, void *user_data)
{
    (void) conn;
    (void) user_data;

    if (RAND_bytes(cid->data, (int) length) != 1 || RAND_bytes(token->data, sizeof(token->data)) != 1) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }

    cid->datalen = length;

    return 0;
}

static ngtcp2_conn *psr_http_quic_get_conn(ngtcp2_crypto_conn_ref *reference)
{
    return ((psr_http_quic_connection *) reference->user_data)->conn;
}

static bool psr_http_quic_refuse_engine(zend_string *reason)
{
    psr_http_quic_failure failure = {
        .event = PSR_HTTP_QUIC_HANDSHAKE,
        .reason = reason,
        .alert = 80,
        .has_alert = true,
    };

    psr_http_quic_throw(&failure);
    zend_string_release(reason);

    return false;
}

static bool psr_http_quic_engine_open(psr_http_quic_connection *connection, const ngtcp2_transport_params *parameters)
{
    ngtcp2_cid destination = {.datalen = PSR_HTTP_QUIC_CONNECTION_ID_LENGTH};
    ngtcp2_cid source = {.datalen = PSR_HTTP_QUIC_CONNECTION_ID_LENGTH};

    if (RAND_bytes(destination.data, PSR_HTTP_QUIC_CONNECTION_ID_LENGTH) != 1 || RAND_bytes(source.data, PSR_HTTP_QUIC_CONNECTION_ID_LENGTH) != 1) {
        return psr_http_quic_refuse_engine(psr_http_quic_tls_error("generate connection IDs"));
    }

    ngtcp2_settings settings;

    ngtcp2_settings_default(&settings);
    settings.initial_ts = psr_http_quic_now();
    settings.no_pmtud = 1;

    ngtcp2_callbacks callbacks = {
        .client_initial = ngtcp2_crypto_client_initial_cb,
        .recv_crypto_data = psr_http_quic_tls_recv_crypto_data,
        .handshake_completed = psr_http_quic_tls_handshake_completed,
        .encrypt = ngtcp2_crypto_encrypt_cb,
        .decrypt = ngtcp2_crypto_decrypt_cb,
        .hp_mask = ngtcp2_crypto_hp_mask_cb,
        .recv_retry = ngtcp2_crypto_recv_retry_cb,
        .rand = psr_http_quic_rand,
        .update_key = ngtcp2_crypto_update_key_cb,
        .delete_crypto_aead_ctx = ngtcp2_crypto_delete_crypto_aead_ctx_cb,
        .delete_crypto_cipher_ctx = ngtcp2_crypto_delete_crypto_cipher_ctx_cb,
        .version_negotiation = ngtcp2_crypto_version_negotiation_cb,
        .get_new_connection_id2 = psr_http_quic_new_connection_id,
        .get_path_challenge_data2 = ngtcp2_crypto_get_path_challenge_data2_cb,
    };
    ngtcp2_path path = psr_http_quic_path(connection);

    int created = ngtcp2_conn_client_new(&connection->conn, &destination, &source, &path, NGTCP2_PROTO_VER_V1, &callbacks, &settings, parameters, NULL, connection);

    if (created != 0) {
        connection->conn = NULL;

        return psr_http_quic_refuse_engine(zend_strpprintf(0, "ngtcp2 could not create the connection (%s)", ngtcp2_strerror(created)));
    }

    ngtcp2_conn_set_tls_native_handle(connection->conn, connection->ossl);

    return true;
}

static bool psr_http_quic_read_parameters(HashTable *table, ngtcp2_transport_params *parameters)
{
    zend_long values[sizeof(psr_http_quic_parameters) / sizeof(psr_http_quic_parameters[0])];

    for (size_t index = 0; index < sizeof(psr_http_quic_parameters) / sizeof(psr_http_quic_parameters[0]); index++) {
        const psr_http_quic_parameter *parameter = &psr_http_quic_parameters[index];
        zval *value = zend_hash_str_find_deref(table, parameter->key, strlen(parameter->key));

        if (value == NULL || Z_TYPE_P(value) != IS_LONG || Z_LVAL_P(value) < parameter->minimum || Z_LVAL_P(value) > parameter->maximum) {
            zend_argument_value_error(5, "must have the key \"%s\" with an int from " ZEND_LONG_FMT " to " ZEND_LONG_FMT, parameter->key, parameter->minimum, parameter->maximum);

            return false;
        }

        values[index] = Z_LVAL_P(value);
    }

    ngtcp2_transport_params_default(parameters);
    parameters->max_idle_timeout = (uint64_t) values[0] * NGTCP2_MILLISECONDS;
    parameters->initial_max_data = (uint64_t) values[1];
    parameters->initial_max_stream_data_bidi_local = (uint64_t) values[2];
    parameters->initial_max_stream_data_bidi_remote = (uint64_t) values[3];
    parameters->initial_max_stream_data_uni = (uint64_t) values[4];
    parameters->initial_max_streams_bidi = (uint64_t) values[5];
    parameters->initial_max_streams_uni = (uint64_t) values[6];
    parameters->ack_delay_exponent = (uint64_t) values[7];
    parameters->max_ack_delay = (uint64_t) values[8] * NGTCP2_MILLISECONDS;
    parameters->active_connection_id_limit = (uint64_t) values[9];

    return true;
}

static bool psr_http_quic_read_alpn(HashTable *alpn)
{
    zval *entry;

    if (zend_hash_num_elements(alpn) == 0) {
        zend_argument_value_error(4, "must not be empty");

        return false;
    }

    ZEND_HASH_FOREACH_VAL(alpn, entry) {
        ZVAL_DEREF(entry);

        if (Z_TYPE_P(entry) != IS_STRING || Z_STRLEN_P(entry) == 0 || Z_STRLEN_P(entry) > 255) {
            zend_argument_value_error(4, "must hold only strings of 1 to 255 bytes");

            return false;
        }
    } ZEND_HASH_FOREACH_END();

    return true;
}

static zend_object *psr_http_quic_connection_create(zend_class_entry *ce)
{
    psr_http_quic_connection *connection = zend_object_alloc(sizeof(psr_http_quic_connection), ce);

    memset(connection, 0, offsetof(psr_http_quic_connection, std));
    connection->fd = -1;
    ZVAL_UNDEF(&connection->socket);
    connection->conn_ref.get_conn = psr_http_quic_get_conn;
    connection->conn_ref.user_data = connection;

    zend_object_std_init(&connection->std, ce);
    object_properties_init(&connection->std, ce);
    connection->std.handlers = &psr_http_quic_connection_handlers;

    return &connection->std;
}

static void psr_http_quic_connection_free(zend_object *object)
{
    psr_http_quic_connection *connection = psr_http_quic_from(object);

    psr_http_quic_tls_free(connection);

    if (connection->conn != NULL) {
        ngtcp2_conn_del(connection->conn);
        connection->conn = NULL;
    }

    zval_ptr_dtor(&connection->socket);
    ZVAL_UNDEF(&connection->socket);

    if (connection->failure.reason != NULL) {
        zend_string_release(connection->failure.reason);
        connection->failure.reason = NULL;
    }

    ERR_clear_error();
    zend_object_std_dtor(object);
}

void psr_http_quic_connection_init(zend_class_entry *ce)
{
    ce->create_object = psr_http_quic_connection_create;

    memcpy(&psr_http_quic_connection_handlers, zend_get_std_object_handlers(), sizeof(zend_object_handlers));
    psr_http_quic_connection_handlers.offset = offsetof(psr_http_quic_connection, std);
    psr_http_quic_connection_handlers.free_obj = psr_http_quic_connection_free;
    psr_http_quic_connection_handlers.clone_obj = NULL;
}

static void psr_http_quic_not_built(const char *method)
{
    zend_throw_error(NULL, "psr_http: %s is not built yet", method);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, __construct)
{
    ZEND_PARSE_PARAMETERS_NONE();
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, connect)
{
    zend_string *host;
    zend_long port;
    zend_string *server_name;
    HashTable *alpn;
    HashTable *table;
    ngtcp2_transport_params parameters;

    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_PATH_STR(host)
        Z_PARAM_LONG(port)
        Z_PARAM_PATH_STR(server_name)
        Z_PARAM_ARRAY_HT(alpn)
        Z_PARAM_ARRAY_HT(table)
    ZEND_PARSE_PARAMETERS_END();

    if (port < 1 || port > 65535) {
        zend_argument_value_error(2, "must be between 1 and 65535");
        RETURN_THROWS();
    }

    if (!psr_http_quic_read_alpn(alpn) || !psr_http_quic_read_parameters(table, &parameters)) {
        RETURN_THROWS();
    }

    object_init_ex(return_value, psr_http_quic_connection_ce);
    psr_http_quic_connection *connection = psr_http_quic_from(Z_OBJ_P(return_value));

    if (!psr_http_quic_socket_open(connection, ZSTR_VAL(host), port)
        || !psr_http_quic_tls_open(connection, server_name, alpn)
        || !psr_http_quic_engine_open(connection, &parameters)) {
        zval_ptr_dtor(return_value);
        ZVAL_NULL(return_value);
        RETURN_THROWS();
    }

    psr_http_quic_flush(connection);
    ERR_clear_error();

    if (psr_http_quic_rethrow(connection)) {
        zval_ptr_dtor(return_value);
        ZVAL_NULL(return_value);
        RETURN_THROWS();
    }
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, socket)
{
    ZEND_PARSE_PARAMETERS_NONE();

    RETURN_COPY(&PSR_HTTP_QUIC_THIS()->socket);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, nextTimer)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    ngtcp2_tstamp expiry = ngtcp2_conn_get_expiry(connection->conn);

    if (expiry == UINT64_MAX) {
        RETURN_NULL();
    }

    ngtcp2_tstamp now = psr_http_quic_now();

    RETURN_DOUBLE(expiry > now ? (double) (expiry - now) / (double) NGTCP2_SECONDS : 0.0);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, process)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    psr_http_quic_socket_receive(connection, PSR_HTTP_QUIC_DATAGRAMS_PER_PROCESS, psr_http_quic_receive);

    if (!connection->failed) {
        ngtcp2_tstamp now = psr_http_quic_now();

        if (ngtcp2_conn_get_expiry(connection->conn) <= now) {
            int expired = ngtcp2_conn_handle_expiry(connection->conn, now);

            if (expired != 0) {
                psr_http_quic_engine_error(connection, expired);
            }
        }
    }

    psr_http_quic_flush(connection);
    ERR_clear_error();

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, established)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    RETURN_BOOL(connection->verdict == PSR_HTTP_QUIC_VERDICT_SPENT && ngtcp2_conn_get_handshake_completed2(connection->conn));
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, answered)
{
    ZEND_PARSE_PARAMETERS_NONE();

    RETURN_BOOL(PSR_HTTP_QUIC_THIS()->answered);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, alpn)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    const unsigned char *selected = NULL;
    unsigned int length = 0;

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    SSL_get0_alpn_selected(connection->ssl, &selected, &length);

    if (selected == NULL || length == 0) {
        RETURN_EMPTY_STRING();
    }

    RETURN_STRINGL((const char *) selected, length);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, openBidirectional)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("openBidirectional");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, availableBidirectional)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("availableBidirectional");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, openUnidirectional)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("openUnidirectional");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, write)
{
    zend_long stream;
    zend_string *bytes;
    bool fin = false;

    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_LONG(stream)
        Z_PARAM_STR(bytes)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(fin)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("write");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, writable)
{
    zend_long stream;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("writable");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, read)
{
    zend_long stream;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("read");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, finished)
{
    zend_long stream;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("finished");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, incoming)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("incoming");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, resetReceived)
{
    zend_long stream;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("resetReceived");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, stopReceived)
{
    zend_long stream;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(stream)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("stopReceived");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, reset)
{
    zend_long stream;
    zend_long code;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(stream)
        Z_PARAM_LONG(code)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("reset");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, stop)
{
    zend_long stream;
    zend_long code;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(stream)
        Z_PARAM_LONG(code)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("stop");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, keepAlive)
{
    bool on;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_BOOL(on)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("keepAlive");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, close)
{
    zend_long code;
    zend_string *reason = NULL;

    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_LONG(code)
        Z_PARAM_OPTIONAL
        Z_PARAM_STR(reason)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (code < 0 || (uint64_t) code > NGTCP2_MAX_VARINT) {
        zend_throw_exception_ex(spl_ce_LogicException, 0, ZEND_LONG_FMT " cannot be a QUIC variable-length integer; keep it between 0 and 2^62 - 1.", code);
        RETURN_THROWS();
    }

    if (!connection->failed) {
        ngtcp2_ccerr ccerr;
        size_t length = reason == NULL ? 0 : MIN(ZSTR_LEN(reason), PSR_HTTP_QUIC_MAX_REASON_LENGTH);

        ngtcp2_ccerr_default(&ccerr);
        ngtcp2_ccerr_set_application_error(&ccerr, (uint64_t) code, length == 0 ? NULL : (const uint8_t *) ZSTR_VAL(reason), length);
        psr_http_quic_send_close(connection, &ccerr);
        psr_http_quic_record(connection, (psr_http_quic_failure) {
            .event = PSR_HTTP_QUIC_CLOSED,
            .error = code,
            .has_error = true,
            .application = true,
            .reason = reason == NULL ? ZSTR_EMPTY_ALLOC() : zend_string_copy(reason),
        });
    }

    psr_http_quic_socket_close(connection);
    ERR_clear_error();
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, closed)
{
    ZEND_PARSE_PARAMETERS_NONE();

    RETURN_BOOL(PSR_HTTP_QUIC_THIS()->failed);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, pendingCertificates)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (connection->failed || connection->verdict != PSR_HTTP_QUIC_VERDICT_PENDING || connection->chain == NULL) {
        RETURN_NULL();
    }

    GC_ADDREF(connection->chain);
    RETURN_ARR(connection->chain);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, verdict)
{
    zend_long alert;
    bool alert_is_null = true;
    zend_string *message = NULL;

    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_LONG_OR_NULL(alert, alert_is_null)
        Z_PARAM_OPTIONAL
        Z_PARAM_STR(message)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (!alert_is_null && (alert < 0 || alert > 255)) {
        zend_argument_value_error(1, "must be null or a TLS alert from 0 to 255");
        RETURN_THROWS();
    }

    if (connection->failed || connection->verdict != PSR_HTTP_QUIC_VERDICT_PENDING) {
        zend_throw_exception(spl_ce_LogicException, PSR_HTTP_QUIC_NO_VERDICT, 0);
        RETURN_THROWS();
    }

    if (alert_is_null) {
        connection->verdict = PSR_HTTP_QUIC_VERDICT_ACCEPTED;

        int resumed = psr_http_quic_resume(connection);

        if (resumed != 0) {
            psr_http_quic_engine_error(connection, resumed);
        }

        psr_http_quic_flush(connection);
        ERR_clear_error();

        if (psr_http_quic_rethrow(connection)) {
            RETURN_THROWS();
        }

        return;
    }

    connection->verdict = PSR_HTTP_QUIC_VERDICT_REJECTED;
    psr_http_quic_record(connection, (psr_http_quic_failure) {
        .event = PSR_HTTP_QUIC_HANDSHAKE,
        .reason = message == NULL ? ZSTR_EMPTY_ALLOC() : zend_string_copy(message),
        .alert = alert,
        .has_alert = true,
    });
    psr_http_quic_resume(connection);

    ngtcp2_ccerr ccerr;
    uint8_t raised = ngtcp2_conn_get_tls_alert2(connection->conn);

    ngtcp2_ccerr_default(&ccerr);
    ngtcp2_ccerr_set_tls_alert(&ccerr, raised != 0 ? raised : (uint8_t) alert, NULL, 0);
    psr_http_quic_send_close(connection, &ccerr);
    ERR_clear_error();
}
