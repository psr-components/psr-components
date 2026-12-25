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
#define PSR_HTTP_QUIC_UNREACHABLE_PROBES 2

ZEND_TLS uint64_t psr_http_quic_opened;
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

ngtcp2_tstamp psr_http_quic_now(void)
{
    struct timespec now;

    clock_gettime(CLOCK_MONOTONIC, &now);

    return (ngtcp2_tstamp) now.tv_sec * NGTCP2_SECONDS + (ngtcp2_tstamp) now.tv_nsec;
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

static ngtcp2_duration psr_http_quic_idle_timeout(const psr_http_quic_connection *connection)
{
    const ngtcp2_transport_params *local = ngtcp2_conn_get_local_transport_params2(connection->conn);
    const ngtcp2_transport_params *remote = ngtcp2_conn_get_remote_transport_params2(connection->conn);
    ngtcp2_duration idle = local->max_idle_timeout;

    if (ngtcp2_conn_get_handshake_completed2(connection->conn) && remote != NULL && remote->max_idle_timeout != 0 && (idle == 0 || remote->max_idle_timeout < idle)) {
        idle = remote->max_idle_timeout;
    }

    return idle == 0 ? 0 : MAX(idle, 3 * ngtcp2_conn_get_pto2(connection->conn));
}

static void psr_http_quic_drained(psr_http_quic_connection *connection)
{
    if (connection->stateless_reset) {
        psr_http_quic_record(connection, (psr_http_quic_failure) {.event = PSR_HTTP_QUIC_STATELESS_RESET});
    } else {
        const ngtcp2_ccerr *ccerr = ngtcp2_conn_get_ccerr2(connection->conn);

        psr_http_quic_record(connection, (psr_http_quic_failure) {
            .event = PSR_HTTP_QUIC_PEER_CLOSED,
            .error = (zend_long) ccerr->error_code,
            .has_error = true,
            .application = ccerr->type == NGTCP2_CCERR_TYPE_APPLICATION,
            .reason = ccerr->reasonlen == 0 ? ZSTR_EMPTY_ALLOC() : zend_string_init((const char *) ccerr->reason, ccerr->reasonlen, false),
        });
    }

    connection->serving = true;
}

static void psr_http_quic_crypto_failed(psr_http_quic_connection *connection)
{
    uint8_t alert = ngtcp2_conn_get_tls_alert2(connection->conn);
    ngtcp2_ccerr ccerr;

    if (alert == 0) {
        alert = 80;
    }

    zend_string *reason = psr_http_quic_tls_error("complete the TLS handshake");

    ngtcp2_ccerr_default(&ccerr);
    ngtcp2_ccerr_set_tls_alert(&ccerr, alert, NULL, 0);
    psr_http_quic_send_close(connection, &ccerr);
    psr_http_quic_record(connection, (psr_http_quic_failure) {
        .event = PSR_HTTP_QUIC_HANDSHAKE,
        .reason = reason,
        .alert = alert,
        .has_alert = true,
    });
}

void psr_http_quic_network_refused(psr_http_quic_connection *connection)
{
    if (connection->failed) {
        return;
    }

    if (!connection->answered) {
        psr_http_quic_record(connection, (psr_http_quic_failure) {.event = PSR_HTTP_QUIC_REFUSED});

        return;
    }

    connection->unreachable = true;
}

static void psr_http_quic_silent_probe(psr_http_quic_connection *connection, const ngtcp2_conn_info *before)
{
    ngtcp2_conn_info after;

    ngtcp2_conn_get_conn_info2(connection->conn, &after);

    if (after.pkt_sent <= before->pkt_sent || after.bytes_in_flight <= before->bytes_in_flight) {
        return;
    }

    if (++connection->silent_probes >= PSR_HTTP_QUIC_UNREACHABLE_PROBES) {
        psr_http_quic_record(connection, (psr_http_quic_failure) {.event = ngtcp2_conn_get_handshake_completed2(connection->conn) ? PSR_HTTP_QUIC_UNREACHABLE : PSR_HTTP_QUIC_REFUSED});
        connection->serving = true;
    }
}

static void psr_http_quic_keep_alive(psr_http_quic_connection *connection)
{
    ngtcp2_duration idle = psr_http_quic_idle_timeout(connection);

    ngtcp2_conn_set_keep_alive_timeout(connection->conn, connection->keep_alive && idle > 0 ? idle / 2 : UINT64_MAX);
}

void psr_http_quic_engine_error(psr_http_quic_connection *connection, int error)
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

    switch (error) {
        case NGTCP2_ERR_DRAINING:
            psr_http_quic_drained(connection);

            return;
        case NGTCP2_ERR_RECV_VERSION_NEGOTIATION:
            psr_http_quic_record(connection, (psr_http_quic_failure) {.event = PSR_HTTP_QUIC_VERSION_NEGOTIATION});

            return;
        case NGTCP2_ERR_CRYPTO:
            psr_http_quic_crypto_failed(connection);

            return;
        case NGTCP2_ERR_IDLE_CLOSE:
        case NGTCP2_ERR_HANDSHAKE_TIMEOUT:
            psr_http_quic_record(connection, (psr_http_quic_failure) {
                .event = PSR_HTTP_QUIC_IDLE,
                .nanoseconds = (zend_long) psr_http_quic_idle_timeout(connection),
                .has_nanoseconds = true,
            });

            return;
        default:
            break;
    }

    if (error != NGTCP2_ERR_CLOSING && error != NGTCP2_ERR_DROP_CONN) {
        ngtcp2_ccerr ccerr;

        ngtcp2_ccerr_default(&ccerr);
        ngtcp2_ccerr_set_liberr(&ccerr, error, NULL, 0);
        psr_http_quic_send_close(connection, &ccerr);
    }

    psr_http_quic_record(connection, (psr_http_quic_failure) {
        .event = PSR_HTTP_QUIC_PROTOCOL,
        .error = (zend_long) ngtcp2_err_infer_quic_transport_error_code(error),
        .has_error = true,
        .reason = zend_strpprintf(0, "%s.", ngtcp2_strerror(error)),
    });
}

bool psr_http_quic_established(const psr_http_quic_connection *connection)
{
    return connection->verdict == PSR_HTTP_QUIC_VERDICT_SPENT && ngtcp2_conn_get_handshake_completed2(connection->conn);
}

void psr_http_quic_flush(psr_http_quic_connection *connection)
{
    if (connection->failed || psr_http_quic_socket_lost(connection)) {
        return;
    }

    psr_http_quic_streams_settle(connection);

    uint8_t buffer[NGTCP2_MAX_PMTUD_UDP_PAYLOAD_SIZE];
    ngtcp2_tstamp now = psr_http_quic_now();
    size_t limit = MIN(sizeof(buffer), ngtcp2_conn_get_max_tx_udp_payload_size2(connection->conn));

    for (;;) {
        ngtcp2_path_storage path;
        ngtcp2_pkt_info info;

        ngtcp2_path_storage_zero(&path);

        ngtcp2_ssize written = psr_http_quic_streams_write(connection, &path.path, &info, buffer, limit, now);

        if (written < 0) {
            psr_http_quic_engine_error(connection, (int) written);

            return;
        }

        if (written == 0) {
            break;
        }

        if (!psr_http_quic_socket_send(connection, buffer, (size_t) written)) {
            psr_http_quic_network_refused(connection);

            return;
        }
    }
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

static bool psr_http_quic_version_negotiation(const psr_http_quic_connection *connection, const uint8_t *data, size_t length, bool *supported)
{
    if (length < 7 || (data[0] & 0x80) == 0 || data[1] != 0 || data[2] != 0 || data[3] != 0 || data[4] != 0) {
        return false;
    }

    size_t destination = (size_t) data[5];
    size_t offset = 6 + destination;

    if (offset >= length || destination != connection->source.datalen || memcmp(data + 6, connection->source.data, destination) != 0) {
        return false;
    }

    offset += 1 + (size_t) data[offset];

    if (offset >= length || (length - offset) % 4 != 0) {
        return false;
    }

    *supported = false;

    for (; offset < length; offset += 4) {
        if (data[offset] == 0 && data[offset + 1] == 0 && data[offset + 2] == 0 && data[offset + 3] == 1) {
            *supported = true;
        }
    }

    return true;
}

static void psr_http_quic_receive(psr_http_quic_connection *connection, const uint8_t *data, size_t length)
{
    if (connection->failed) {
        return;
    }

    ngtcp2_conn_info info;

    ngtcp2_conn_get_conn_info2(connection->conn, &info);

    bool supported = true;
    bool negotiation = info.pkt_recv == 0 && psr_http_quic_version_negotiation(connection, data, length, &supported);
    uint64_t opened = psr_http_quic_opened;
    ngtcp2_path path = psr_http_quic_path(connection);
    int read = ngtcp2_conn_read_pkt(connection->conn, &path, NULL, data, length, psr_http_quic_now());

    if (psr_http_quic_opened != opened || negotiation || read == NGTCP2_ERR_RECV_VERSION_NEGOTIATION) {
        connection->answered = true;
    }

    if (connection->unreachable) {
        ngtcp2_conn_info after;

        ngtcp2_conn_get_conn_info2(connection->conn, &after);

        if (after.pkt_recv != info.pkt_recv) {
            connection->unreachable = false;
            connection->silent_probes = 0;
        }
    }

    if (read != 0) {
        psr_http_quic_engine_error(connection, read);
    }

    if (negotiation && !supported) {
        psr_http_quic_record(connection, (psr_http_quic_failure) {.event = PSR_HTTP_QUIC_VERSION_NEGOTIATION});
    }
}

static void psr_http_quic_expire(psr_http_quic_connection *connection)
{
    if (connection->failed) {
        return;
    }

    ngtcp2_tstamp now = psr_http_quic_now();

    if (ngtcp2_conn_get_expiry(connection->conn) <= now) {
        int expired = ngtcp2_conn_handle_expiry(connection->conn, now);

        if (expired != 0) {
            psr_http_quic_engine_error(connection, expired);
        }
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

static int psr_http_quic_decrypt(uint8_t *dest, const ngtcp2_crypto_aead *aead, const ngtcp2_crypto_aead_ctx *aead_ctx, const uint8_t *ciphertext, size_t ciphertextlen, const uint8_t *nonce, size_t noncelen, const uint8_t *aad, size_t aadlen)
{
    int decrypted = ngtcp2_crypto_decrypt_cb(dest, aead, aead_ctx, ciphertext, ciphertextlen, nonce, noncelen, aad, aadlen);

    if (decrypted == 0) {
        psr_http_quic_opened++;
    }

    return decrypted;
}

static int psr_http_quic_recv_retry(ngtcp2_conn *conn, const ngtcp2_pkt_hd *hd, void *user_data)
{
    int accepted = ngtcp2_crypto_recv_retry_cb(conn, hd, user_data);

    if (accepted == 0) {
        ((psr_http_quic_connection *) user_data)->answered = true;
    }

    return accepted;
}

static int psr_http_quic_stateless_reset(ngtcp2_conn *conn, const ngtcp2_pkt_stateless_reset2 *reset, void *user_data)
{
    (void) conn;
    (void) reset;

    ((psr_http_quic_connection *) user_data)->stateless_reset = true;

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
    settings.initial_rtt = 100 * NGTCP2_MILLISECONDS;
    settings.no_pmtud = 1;

    ngtcp2_callbacks callbacks = {
        .client_initial = ngtcp2_crypto_client_initial_cb,
        .recv_crypto_data = psr_http_quic_tls_recv_crypto_data,
        .handshake_completed = psr_http_quic_tls_handshake_completed,
        .encrypt = ngtcp2_crypto_encrypt_cb,
        .decrypt = psr_http_quic_decrypt,
        .hp_mask = ngtcp2_crypto_hp_mask_cb,
        .recv_retry = psr_http_quic_recv_retry,
        .rand = psr_http_quic_rand,
        .update_key = ngtcp2_crypto_update_key_cb,
        .delete_crypto_aead_ctx = ngtcp2_crypto_delete_crypto_aead_ctx_cb,
        .delete_crypto_cipher_ctx = ngtcp2_crypto_delete_crypto_cipher_ctx_cb,
        .version_negotiation = ngtcp2_crypto_version_negotiation_cb,
        .get_new_connection_id2 = psr_http_quic_new_connection_id,
        .get_path_challenge_data2 = ngtcp2_crypto_get_path_challenge_data2_cb,
        .recv_stateless_reset2 = psr_http_quic_stateless_reset,
    };
    psr_http_quic_streams_callbacks(&callbacks);
    ngtcp2_path path = psr_http_quic_path(connection);

    int created = ngtcp2_conn_client_new(&connection->conn, &destination, &source, &path, NGTCP2_PROTO_VER_V1, &callbacks, &settings, parameters, NULL, connection);

    if (created != 0) {
        connection->conn = NULL;

        return psr_http_quic_refuse_engine(zend_strpprintf(0, "ngtcp2 could not create the connection (%s)", ngtcp2_strerror(created)));
    }

    ngtcp2_conn_set_tls_native_handle(connection->conn, connection->ossl);
    connection->source = source;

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
    connection->failed = true;
    connection->failure = (psr_http_quic_failure) {
        .event = PSR_HTTP_QUIC_CLOSED,
        .has_error = true,
        .application = true,
        .reason = ZSTR_EMPTY_ALLOC(),
    };
#ifdef PSR_HTTP_INTEROP
    connection->key_log = -1;
#endif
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

    psr_http_quic_streams_free(connection);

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
    connection->failed = false;
    connection->failure = (psr_http_quic_failure) {0};
    psr_http_quic_streams_init(connection, &parameters);

    if (!psr_http_quic_socket_open(connection, ZSTR_VAL(host), port)
        || !psr_http_quic_tls_open(connection, server_name, alpn)
        || !psr_http_quic_engine_open(connection, &parameters)) {
        zval_ptr_dtor(return_value);
        ZVAL_NULL(return_value);
        RETURN_THROWS();
    }

    psr_http_quic_flush(connection);
    ERR_clear_error();

    if (connection->failed && connection->failure.event != PSR_HTTP_QUIC_REFUSED) {
        psr_http_quic_rethrow(connection);
        zval_ptr_dtor(return_value);
        ZVAL_NULL(return_value);
        RETURN_THROWS();
    }
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, socket)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (Z_ISUNDEF(connection->socket) && psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    RETURN_COPY(&connection->socket);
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
    psr_http_quic_keep_alive(connection);

    ngtcp2_conn_info before;
    bool probing = !connection->failed && connection->unreachable && ngtcp2_conn_get_expiry(connection->conn) <= psr_http_quic_now();

    if (probing) {
        ngtcp2_conn_get_conn_info2(connection->conn, &before);
        probing = before.bytes_in_flight > 0 || !ngtcp2_conn_get_handshake_completed2(connection->conn);
    }

    psr_http_quic_expire(connection);
    psr_http_quic_flush(connection);

    if (probing && !connection->failed) {
        psr_http_quic_silent_probe(connection, &before);
    }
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

    RETURN_BOOL(psr_http_quic_established(connection));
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

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, keepAlive)
{
    bool on;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_BOOL(on)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    connection->keep_alive = on;

    if (!connection->failed) {
        psr_http_quic_keep_alive(connection);
    }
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

    psr_http_quic_tls_chain_array(connection, return_value);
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

    ngtcp2_ccerr_default(&ccerr);
    ngtcp2_ccerr_set_tls_alert(&ccerr, (uint8_t) alert, NULL, 0);
    psr_http_quic_send_close(connection, &ccerr);
    ERR_clear_error();
}
