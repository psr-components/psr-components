#ifndef PSR_HTTP_QUIC_H
#define PSR_HTTP_QUIC_H

#include "php.h"

#include <sys/socket.h>

#include <openssl/ssl.h>
#include <ngtcp2/ngtcp2.h>
#include <ngtcp2/ngtcp2_crypto.h>
#include <ngtcp2/ngtcp2_crypto_ossl.h>

#define PSR_HTTP_QUIC_RESOLVE 1
#define PSR_HTTP_QUIC_CONNECT 2
#define PSR_HTTP_QUIC_REFUSED 3
#define PSR_HTTP_QUIC_UNREACHABLE 4
#define PSR_HTTP_QUIC_VERSION_NEGOTIATION 5
#define PSR_HTTP_QUIC_HANDSHAKE 6
#define PSR_HTTP_QUIC_PROTOCOL 7
#define PSR_HTTP_QUIC_PEER_CLOSED 8
#define PSR_HTTP_QUIC_CLOSED 9
#define PSR_HTTP_QUIC_IDLE 10
#define PSR_HTTP_QUIC_STATELESS_RESET 11

#define PSR_HTTP_QUIC_MAX_REASON_LENGTH 256

extern zend_class_entry *psr_http_quic_connection_ce;
extern zend_class_entry *psr_http_quic_exception_ce;

typedef struct {
    int event;
    zend_long error;
    bool has_error;
    bool application;
    zend_string *reason;
    zend_long alert;
    bool has_alert;
    zend_long nanoseconds;
    bool has_nanoseconds;
} psr_http_quic_failure;

typedef enum {
    PSR_HTTP_QUIC_VERDICT_NONE,
    PSR_HTTP_QUIC_VERDICT_PENDING,
    PSR_HTTP_QUIC_VERDICT_ACCEPTED,
    PSR_HTTP_QUIC_VERDICT_REJECTED,
    PSR_HTTP_QUIC_VERDICT_SPENT
} psr_http_quic_verdict;

typedef struct {
    ngtcp2_conn *conn;
    ngtcp2_crypto_conn_ref conn_ref;
    ngtcp2_crypto_ossl_ctx *ossl;
    SSL_CTX *ssl_ctx;
    SSL *ssl;
    int fd;
    zval socket;
    struct sockaddr_storage local;
    socklen_t local_length;
    struct sockaddr_storage remote;
    socklen_t remote_length;
    bool answered;
    bool failed;
    psr_http_quic_failure failure;
    psr_http_quic_verdict verdict;
    zend_array *chain;
    zend_string *offered_alpn;
    uint8_t pending_alert;
    bool paused;
    bool resuming;
    ngtcp2_encryption_level paused_level;
    zend_object std;
} psr_http_quic_connection;

void psr_http_quic_connection_init(zend_class_entry *ce);

void psr_http_quic_throw(const psr_http_quic_failure *failure);

ngtcp2_tstamp psr_http_quic_now(void);

bool psr_http_quic_record(psr_http_quic_connection *connection, psr_http_quic_failure failure);
void psr_http_quic_fail(psr_http_quic_connection *connection, psr_http_quic_failure failure);
bool psr_http_quic_rethrow(psr_http_quic_connection *connection);
void psr_http_quic_flush(psr_http_quic_connection *connection);
void psr_http_quic_send_close(psr_http_quic_connection *connection, const ngtcp2_ccerr *ccerr);

bool psr_http_quic_socket_open(psr_http_quic_connection *connection, const char *host, zend_long port);
bool psr_http_quic_socket_live(const psr_http_quic_connection *connection);
void psr_http_quic_socket_send(psr_http_quic_connection *connection, const uint8_t *data, size_t length);
size_t psr_http_quic_socket_receive(psr_http_quic_connection *connection, size_t limit, void (*each)(psr_http_quic_connection *connection, const uint8_t *data, size_t length));
void psr_http_quic_socket_close(psr_http_quic_connection *connection);

bool psr_http_quic_tls_open(psr_http_quic_connection *connection, zend_string *server_name, HashTable *alpn);
void psr_http_quic_tls_free(psr_http_quic_connection *connection);
int psr_http_quic_tls_recv_crypto_data(ngtcp2_conn *conn, ngtcp2_encryption_level level, uint64_t offset, const uint8_t *data, size_t length, void *user_data);
int psr_http_quic_tls_handshake_completed(ngtcp2_conn *conn, void *user_data);
zend_string *psr_http_quic_tls_error(const char *what);

#endif
