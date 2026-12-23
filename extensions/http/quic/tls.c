#ifdef HAVE_CONFIG_H
#  include <config.h>
#endif

#include "php.h"
#include "zend_smart_str.h"

#include <arpa/inet.h>
#include <stdlib.h>
#include <string.h>

#include <openssl/err.h>
#include <openssl/ssl.h>
#include <openssl/x509.h>
#include <openssl/x509_vfy.h>

#ifdef PSR_HTTP_INTEROP
#  include <fcntl.h>
#  include <sys/stat.h>
#  include <sys/uio.h>
#  include <unistd.h>
#endif

#include "quic.h"

#define PSR_HTTP_QUIC_CIPHERSUITES "TLS_AES_128_GCM_SHA256:TLS_AES_256_GCM_SHA384:TLS_CHACHA20_POLY1305_SHA256"
#define PSR_HTTP_QUIC_SIGNATURE_ALGORITHMS "ecdsa_secp256r1_sha256:ecdsa_secp384r1_sha384:rsa_pss_rsae_sha256:rsa_pss_rsae_sha384:rsa_pss_rsae_sha512:ed25519"

zend_string *psr_http_quic_tls_error(const char *what)
{
    char detail[256];
    unsigned long error = ERR_peek_last_error();

    if (error == 0) {
        snprintf(detail, sizeof(detail), "no reason given");
    } else {
        ERR_error_string_n(error, detail, sizeof(detail));
    }

    ERR_clear_error();

    return zend_strpprintf(0, "OpenSSL could not %s (%s)", what, detail);
}

static psr_http_quic_connection *psr_http_quic_tls_owner(const SSL *ssl)
{
    ngtcp2_crypto_conn_ref *reference = ssl == NULL ? NULL : SSL_get_app_data(ssl);

    return reference == NULL ? NULL : reference->user_data;
}

static int psr_http_quic_tls_x509_error(zend_long alert)
{
    switch (alert) {
        case 40:
            return X509_V_ERR_APPLICATION_VERIFICATION;
        case 42:
            return X509_V_ERR_CERT_REJECTED;
        case 43:
            return X509_V_ERR_INVALID_PURPOSE;
        case 44:
            return X509_V_ERR_CERT_REVOKED;
        case 45:
            return X509_V_ERR_CERT_HAS_EXPIRED;
        case 46:
            return X509_V_ERR_SUBJECT_ISSUER_MISMATCH;
        case 48:
            return X509_V_ERR_UNABLE_TO_GET_ISSUER_CERT_LOCALLY;
        case 51:
            return X509_V_ERR_CERT_SIGNATURE_FAILURE;
        default:
            return X509_V_ERR_UNSPECIFIED;
    }
}

static void psr_http_quic_tls_release_chain(psr_http_quic_certificate *chain, size_t length)
{
    for (size_t index = 0; index < length; index++) {
        free(chain[index].data);
    }

    free(chain);
}

static bool psr_http_quic_tls_der(X509 *certificate, psr_http_quic_certificate *der)
{
    int length = certificate == NULL ? 0 : i2d_X509(certificate, NULL);

    if (length <= 0) {
        return false;
    }

    der->data = malloc((size_t) length);

    if (der->data == NULL) {
        return false;
    }

    unsigned char *cursor = der->data;

    if (i2d_X509(certificate, &cursor) != length) {
        free(der->data);
        der->data = NULL;

        return false;
    }

    der->length = (size_t) length;

    return true;
}

static X509 *psr_http_quic_tls_presented(X509_STORE_CTX *store, int index)
{
    STACK_OF(X509) *untrusted = X509_STORE_CTX_get0_untrusted(store);

    return untrusted != NULL && sk_X509_num(untrusted) > 0 ? sk_X509_value(untrusted, index) : X509_STORE_CTX_get0_cert(store);
}

static int psr_http_quic_tls_presented_count(X509_STORE_CTX *store)
{
    STACK_OF(X509) *untrusted = X509_STORE_CTX_get0_untrusted(store);
    int count = untrusted == NULL ? 0 : sk_X509_num(untrusted);

    return count > 0 ? count : 1;
}

static bool psr_http_quic_tls_chain(X509_STORE_CTX *store, psr_http_quic_connection *connection)
{
    int count = psr_http_quic_tls_presented_count(store);
    psr_http_quic_certificate *chain = calloc((size_t) count, sizeof(*chain));

    if (chain == NULL) {
        return false;
    }

    for (int index = 0; index < count; index++) {
        if (!psr_http_quic_tls_der(psr_http_quic_tls_presented(store, index), &chain[index])) {
            psr_http_quic_tls_release_chain(chain, (size_t) count);

            return false;
        }
    }

    connection->chain = chain;
    connection->chain_length = (size_t) count;

    return true;
}

static bool psr_http_quic_tls_same_chain(const psr_http_quic_connection *connection, X509_STORE_CTX *store)
{
    int count = psr_http_quic_tls_presented_count(store);

    if (connection->chain == NULL || (size_t) count != connection->chain_length) {
        return false;
    }

    for (int index = 0; index < count; index++) {
        psr_http_quic_certificate presented = {0};

        if (!psr_http_quic_tls_der(psr_http_quic_tls_presented(store, index), &presented)) {
            return false;
        }

        bool same = presented.length == connection->chain[index].length && memcmp(presented.data, connection->chain[index].data, presented.length) == 0;
        free(presented.data);

        if (!same) {
            return false;
        }
    }

    return true;
}

static void psr_http_quic_tls_forget_chain(psr_http_quic_connection *connection)
{
    if (connection->chain != NULL) {
        psr_http_quic_tls_release_chain(connection->chain, connection->chain_length);
        connection->chain = NULL;
        connection->chain_length = 0;
    }
}

void psr_http_quic_tls_chain_array(const psr_http_quic_connection *connection, zval *array)
{
    array_init_size(array, (uint32_t) connection->chain_length);

    for (size_t index = 0; index < connection->chain_length; index++) {
        add_next_index_stringl(array, (const char *) connection->chain[index].data, connection->chain[index].length);
    }
}

static int psr_http_quic_tls_refuse(X509_STORE_CTX *store, int error)
{
    X509_STORE_CTX_set_error(store, error);

    return 0;
}

static bool psr_http_quic_tls_alpn_selected(psr_http_quic_connection *connection, const SSL *ssl)
{
    const unsigned char *selected = NULL;
    unsigned int length = 0;

    SSL_get0_alpn_selected(ssl, &selected, &length);

    if (selected != NULL && length > 0) {
        return true;
    }

    psr_http_quic_record(connection, (psr_http_quic_failure) {
        .event = PSR_HTTP_QUIC_HANDSHAKE,
        .reason = zend_string_copy(connection->no_alpn_reason),
        .alert = 120,
        .has_alert = true,
    });
    connection->pending_alert = 120;

    return false;
}

static int psr_http_quic_tls_verify(X509_STORE_CTX *store, void *argument)
{
    (void) argument;

    SSL *ssl = X509_STORE_CTX_get_ex_data(store, SSL_get_ex_data_X509_STORE_CTX_idx());
    psr_http_quic_connection *connection = psr_http_quic_tls_owner(ssl);

    if (connection == NULL) {
        return psr_http_quic_tls_refuse(store, X509_V_ERR_UNSPECIFIED);
    }

    if (connection->verdict == PSR_HTTP_QUIC_VERDICT_REJECTED) {
        return psr_http_quic_tls_refuse(store, psr_http_quic_tls_x509_error(connection->failure.alert));
    }

    if (connection->failed) {
        return psr_http_quic_tls_refuse(store, X509_V_ERR_UNSPECIFIED);
    }

    switch (connection->verdict) {
        case PSR_HTTP_QUIC_VERDICT_NONE:
            if (!psr_http_quic_tls_alpn_selected(connection, ssl)) {
                return psr_http_quic_tls_refuse(store, X509_V_ERR_APPLICATION_VERIFICATION);
            }

            if (!psr_http_quic_tls_chain(store, connection)) {
                return psr_http_quic_tls_refuse(store, X509_V_ERR_UNSPECIFIED);
            }

            connection->verdict = PSR_HTTP_QUIC_VERDICT_PENDING;

            return SSL_set_retry_verify(ssl) == 1 ? 1 : psr_http_quic_tls_refuse(store, X509_V_ERR_UNSPECIFIED);
        case PSR_HTTP_QUIC_VERDICT_PENDING:
            if (!psr_http_quic_tls_same_chain(connection, store)) {
                return psr_http_quic_tls_refuse(store, X509_V_ERR_UNSPECIFIED);
            }

            return SSL_set_retry_verify(ssl) == 1 ? 1 : psr_http_quic_tls_refuse(store, X509_V_ERR_UNSPECIFIED);
        case PSR_HTTP_QUIC_VERDICT_ACCEPTED: {
            bool same = psr_http_quic_tls_same_chain(connection, store);

            connection->verdict = PSR_HTTP_QUIC_VERDICT_SPENT;
            psr_http_quic_tls_forget_chain(connection);

            return same ? 1 : psr_http_quic_tls_refuse(store, X509_V_ERR_UNSPECIFIED);
        }
        default:
            return psr_http_quic_tls_refuse(store, X509_V_ERR_UNSPECIFIED);
    }
}

int psr_http_quic_tls_recv_crypto_data(ngtcp2_conn *conn, ngtcp2_encryption_level level, uint64_t offset, const uint8_t *data, size_t length, void *user_data)
{
    psr_http_quic_connection *connection = user_data;
    (void) offset;

    if (connection->resuming && length == 0) {
        level = connection->paused_level;
    }

    if (ngtcp2_crypto_read_write_crypto_data(conn, level, data, length) == 0) {
        return 0;
    }

    if (SSL_want_retry_verify(connection->ssl) && connection->verdict == PSR_HTTP_QUIC_VERDICT_PENDING) {
        if (!connection->paused) {
            connection->paused = true;
            connection->paused_level = level;

            return 0;
        }

        if (level == connection->paused_level) {
            return 0;
        }
    }

    int error = ngtcp2_conn_get_tls_error2(conn);

    return error != 0 ? error : NGTCP2_ERR_CRYPTO;
}

int psr_http_quic_tls_handshake_completed(ngtcp2_conn *conn, void *user_data)
{
    psr_http_quic_connection *connection = user_data;
    (void) conn;

    return connection->verdict == PSR_HTTP_QUIC_VERDICT_SPENT && !connection->failed ? 0 : NGTCP2_ERR_CALLBACK_FAILURE;
}

static bool psr_http_quic_tls_is_address(const char *name)
{
    unsigned char address[sizeof(struct in6_addr)];

    return inet_pton(AF_INET, name, address) == 1 || inet_pton(AF_INET6, name, address) == 1;
}

static bool psr_http_quic_tls_alpn(psr_http_quic_connection *connection, SSL *ssl, HashTable *alpn)
{
    size_t length = 0;
    zval *entry;
    smart_str offered = {0};

    ZEND_HASH_FOREACH_VAL(alpn, entry) {
        ZVAL_DEREF(entry);
        length += 1 + Z_STRLEN_P(entry);

        if (offered.s != NULL) {
            smart_str_appendl(&offered, ", ", 2);
        }

        smart_str_append(&offered, Z_STR_P(entry));
    } ZEND_HASH_FOREACH_END();

    smart_str_0(&offered);
    connection->no_alpn_reason = zend_strpprintf(0, "the server selected no application protocol; the client offered %s", ZSTR_VAL(offered.s));
    smart_str_free(&offered);

    if (length > UINT16_MAX) {
        return false;
    }

    unsigned char *wire = emalloc(length);
    unsigned char *cursor = wire;

    ZEND_HASH_FOREACH_VAL(alpn, entry) {
        ZVAL_DEREF(entry);
        *cursor++ = (unsigned char) Z_STRLEN_P(entry);
        memcpy(cursor, Z_STRVAL_P(entry), Z_STRLEN_P(entry));
        cursor += Z_STRLEN_P(entry);
    } ZEND_HASH_FOREACH_END();

    bool set = SSL_set_alpn_protos(ssl, wire, (unsigned int) length) == 0;
    efree(wire);

    return set;
}

#ifdef PSR_HTTP_INTEROP
static void psr_http_quic_tls_key_log_line(const SSL *ssl, const char *line)
{
    psr_http_quic_connection *connection = psr_http_quic_tls_owner(ssl);

    if (connection == NULL || connection->key_log < 0) {
        return;
    }

    struct iovec parts[2] = {
        {.iov_base = (void *) line, .iov_len = strlen(line)},
        {.iov_base = (void *) "\n", .iov_len = 1},
    };
    ssize_t written = writev(connection->key_log, parts, 2);
    (void) written;
}

static void psr_http_quic_tls_key_log_open(psr_http_quic_connection *connection)
{
    const char *path = getenv("SSLKEYLOGFILE");

    if (path == NULL || path[0] == '\0') {
        return;
    }

    int descriptor = open(path, O_WRONLY | O_APPEND | O_CREAT | O_CLOEXEC | O_NOFOLLOW | O_NONBLOCK, 0600);

    if (descriptor < 0) {
        return;
    }

    struct stat status;

    if (fstat(descriptor, &status) != 0 || !S_ISREG(status.st_mode)) {
        close(descriptor);

        return;
    }

    connection->key_log = descriptor;
    SSL_CTX_set_keylog_callback(connection->ssl_ctx, psr_http_quic_tls_key_log_line);
}

static void psr_http_quic_tls_key_log_close(psr_http_quic_connection *connection)
{
    if (connection->key_log >= 0) {
        close(connection->key_log);
        connection->key_log = -1;
    }
}
#endif

static bool psr_http_quic_tls_refuse_setup(const char *what)
{
    psr_http_quic_failure failure = {
        .event = PSR_HTTP_QUIC_HANDSHAKE,
        .reason = psr_http_quic_tls_error(what),
        .alert = 80,
        .has_alert = true,
    };

    psr_http_quic_throw(&failure);
    zend_string_release(failure.reason);

    return false;
}

bool psr_http_quic_tls_open(psr_http_quic_connection *connection, zend_string *server_name, HashTable *alpn)
{
    connection->ssl_ctx = SSL_CTX_new(TLS_client_method());

    if (connection->ssl_ctx == NULL) {
        return psr_http_quic_tls_refuse_setup("create a TLS context");
    }

    if (SSL_CTX_set_min_proto_version(connection->ssl_ctx, TLS1_3_VERSION) != 1 || SSL_CTX_set_max_proto_version(connection->ssl_ctx, TLS1_3_VERSION) != 1) {
        return psr_http_quic_tls_refuse_setup("limit TLS to version 1.3");
    }

    SSL_CTX_set_session_cache_mode(connection->ssl_ctx, SSL_SESS_CACHE_OFF);
    SSL_CTX_set_verify(connection->ssl_ctx, SSL_VERIFY_PEER, NULL);
    SSL_CTX_set_cert_verify_callback(connection->ssl_ctx, psr_http_quic_tls_verify, NULL);
#ifdef PSR_HTTP_INTEROP
    psr_http_quic_tls_key_log_open(connection);
#endif

    connection->ssl = SSL_new(connection->ssl_ctx);

    if (connection->ssl == NULL) {
        return psr_http_quic_tls_refuse_setup("create a TLS session");
    }

    if (ngtcp2_crypto_ossl_configure_client_session(connection->ssl) != 0) {
        return psr_http_quic_tls_refuse_setup("set up TLS for QUIC");
    }

    if (ngtcp2_crypto_ossl_ctx_new(&connection->ossl, connection->ssl) != 0) {
        return psr_http_quic_tls_refuse_setup("allocate the QUIC TLS state");
    }

    SSL_set_app_data(connection->ssl, &connection->conn_ref);
    SSL_set_connect_state(connection->ssl);

    if (SSL_set_ciphersuites(connection->ssl, PSR_HTTP_QUIC_CIPHERSUITES) != 1) {
        return psr_http_quic_tls_refuse_setup("offer the TLS 1.3 cipher suites");
    }

    if (SSL_set1_sigalgs_list(connection->ssl, PSR_HTTP_QUIC_SIGNATURE_ALGORITHMS) != 1) {
        return psr_http_quic_tls_refuse_setup("offer the signature algorithms");
    }

    if (!psr_http_quic_tls_alpn(connection, connection->ssl, alpn)) {
        return psr_http_quic_tls_refuse_setup("offer the application protocols");
    }

    if (ZSTR_LEN(server_name) > 0 && !psr_http_quic_tls_is_address(ZSTR_VAL(server_name)) && SSL_set_tlsext_host_name(connection->ssl, ZSTR_VAL(server_name)) != 1) {
        return psr_http_quic_tls_refuse_setup("set the server name");
    }

    return true;
}

void psr_http_quic_tls_free(psr_http_quic_connection *connection)
{
    if (connection->ssl != NULL) {
        SSL_set_app_data(connection->ssl, NULL);
        SSL_free(connection->ssl);
        connection->ssl = NULL;
    }

    if (connection->ossl != NULL) {
        ngtcp2_crypto_ossl_ctx_del(connection->ossl);
        connection->ossl = NULL;
    }

    if (connection->ssl_ctx != NULL) {
        SSL_CTX_free(connection->ssl_ctx);
        connection->ssl_ctx = NULL;
    }

#ifdef PSR_HTTP_INTEROP
    psr_http_quic_tls_key_log_close(connection);
#endif

    psr_http_quic_tls_forget_chain(connection);

    if (connection->no_alpn_reason != NULL) {
        zend_string_release(connection->no_alpn_reason);
        connection->no_alpn_reason = NULL;
    }
}
