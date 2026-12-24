#ifdef HAVE_CONFIG_H
#  include <config.h>
#endif

#include "php.h"
#include "php_network.h"
#include "php_streams.h"

#include <errno.h>
#include <fcntl.h>
#include <netdb.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/uio.h>
#include <unistd.h>

#include "php_psr_http.h"
#include "quic.h"

#define PSR_HTTP_QUIC_SLOT 65536
#define PSR_HTTP_QUIC_BATCH 8

static void psr_http_quic_socket_throw(int event, const char *reason)
{
    psr_http_quic_failure failure = {
        .event = event,
        .reason = zend_string_init(reason, strlen(reason), false),
    };

    psr_http_quic_throw(&failure);
    zend_string_release(failure.reason);
}

static bool psr_http_quic_socket_drained(int error)
{
    return error == EAGAIN || error == EWOULDBLOCK;
}

static bool psr_http_quic_socket_refuse(int fd, int error)
{
    close(fd);
    psr_http_quic_socket_throw(PSR_HTTP_QUIC_CONNECT, strerror(error));

    return false;
}

bool psr_http_quic_socket_open(psr_http_quic_connection *connection, const char *host, zend_long port)
{
    struct addrinfo hints;
    struct addrinfo *addresses = NULL;
    char service[16];

    memset(&hints, 0, sizeof(hints));
    hints.ai_family = AF_UNSPEC;
    hints.ai_socktype = SOCK_DGRAM;
    hints.ai_flags = AI_NUMERICSERV;
    snprintf(service, sizeof(service), ZEND_LONG_FMT, port);

    int resolved = getaddrinfo(host, service, &hints, &addresses);

    if (resolved != 0 || addresses == NULL) {
        psr_http_quic_socket_throw(PSR_HTTP_QUIC_RESOLVE, resolved == EAI_SYSTEM ? strerror(errno) : gai_strerror(resolved));

        return false;
    }

    if (addresses->ai_addrlen > sizeof(connection->remote)) {
        freeaddrinfo(addresses);
        psr_http_quic_socket_throw(PSR_HTTP_QUIC_RESOLVE, "the address is longer than any socket address this extension knows");

        return false;
    }

    int fd = socket(addresses->ai_family, addresses->ai_socktype, addresses->ai_protocol);

    if (fd < 0) {
        int error = errno;
        freeaddrinfo(addresses);
        psr_http_quic_socket_throw(PSR_HTTP_QUIC_CONNECT, strerror(error));

        return false;
    }

    int flags = fcntl(fd, F_GETFL, 0);

    if (fcntl(fd, F_SETFD, FD_CLOEXEC) != 0 || flags < 0 || fcntl(fd, F_SETFL, flags | O_NONBLOCK) != 0) {
        int error = errno;
        freeaddrinfo(addresses);

        return psr_http_quic_socket_refuse(fd, error);
    }

    if (connect(fd, addresses->ai_addr, addresses->ai_addrlen) != 0) {
        int error = errno;
        freeaddrinfo(addresses);

        return psr_http_quic_socket_refuse(fd, error);
    }

    memcpy(&connection->remote, addresses->ai_addr, addresses->ai_addrlen);
    connection->remote_length = (socklen_t) addresses->ai_addrlen;
    freeaddrinfo(addresses);
    connection->local_length = sizeof(connection->local);

    if (getsockname(fd, (struct sockaddr *) &connection->local, &connection->local_length) != 0) {
        return psr_http_quic_socket_refuse(fd, errno);
    }

    php_stream *stream = php_stream_sock_open_from_socket(fd, NULL);

    if (stream == NULL) {
        close(fd);
        psr_http_quic_socket_throw(PSR_HTTP_QUIC_CONNECT, "PHP could not open a stream on the UDP socket");

        return false;
    }

    php_stream_set_option(stream, PHP_STREAM_OPTION_BLOCKING, 0, NULL);
    php_stream_to_zval(stream, &connection->socket);
    connection->fd = fd;

    return true;
}

bool psr_http_quic_socket_live(const psr_http_quic_connection *connection)
{
    return connection->fd >= 0
        && Z_TYPE(connection->socket) == IS_RESOURCE
        && Z_RES(connection->socket)->type == php_file_le_stream()
        && Z_RES(connection->socket)->ptr != NULL;
}

static void psr_http_quic_socket_drop(psr_http_quic_connection *connection)
{
    connection->fd = -1;
    psr_http_quic_record(connection, (psr_http_quic_failure) {
        .event = PSR_HTTP_QUIC_CLOSED,
        .reason = zend_string_init(ZEND_STRL("the UDP socket was closed outside the connection"), false),
    });
}

static bool psr_http_quic_socket_gone(int error)
{
    return error == EBADF || error == ENOTSOCK;
}

bool psr_http_quic_socket_lost(psr_http_quic_connection *connection)
{
    if (connection->fd < 0 || psr_http_quic_socket_live(connection)) {
        return false;
    }

    psr_http_quic_socket_drop(connection);

    return true;
}

bool psr_http_quic_socket_send(psr_http_quic_connection *connection, const uint8_t *data, size_t length)
{
    if (!psr_http_quic_socket_live(connection)) {
        return true;
    }

    ssize_t sent;

    do {
        sent = send(connection->fd, data, length, MSG_DONTWAIT);
    } while (sent < 0 && errno == EINTR);

    if (sent < 0 && psr_http_quic_socket_gone(errno)) {
        psr_http_quic_socket_drop(connection);

        return true;
    }

    return sent >= 0 || errno != ECONNREFUSED;
}

static unsigned char *psr_http_quic_socket_arena(void)
{
    if (PSR_HTTP_G(arena) == NULL) {
        PSR_HTTP_G(arena) = pemalloc(PSR_HTTP_QUIC_BATCH * PSR_HTTP_QUIC_SLOT, true);
    }

    return PSR_HTTP_G(arena);
}

size_t psr_http_quic_socket_receive(psr_http_quic_connection *connection, size_t limit, void (*each)(psr_http_quic_connection *connection, const uint8_t *data, size_t length))
{
    size_t received = 0;

    if (!psr_http_quic_socket_live(connection)) {
        psr_http_quic_socket_lost(connection);

        return 0;
    }

    unsigned char *arena = psr_http_quic_socket_arena();

#ifdef HAVE_RECVMMSG
    struct mmsghdr messages[PSR_HTTP_QUIC_BATCH];
    struct iovec vectors[PSR_HTTP_QUIC_BATCH];

    while (received < limit) {
        unsigned int wanted = (unsigned int) MIN((size_t) PSR_HTTP_QUIC_BATCH, limit - received);

        memset(messages, 0, sizeof(messages));

        for (unsigned int slot = 0; slot < wanted; slot++) {
            vectors[slot].iov_base = arena + (size_t) slot * PSR_HTTP_QUIC_SLOT;
            vectors[slot].iov_len = PSR_HTTP_QUIC_SLOT;
            messages[slot].msg_hdr.msg_iov = &vectors[slot];
            messages[slot].msg_hdr.msg_iovlen = 1;
        }

        int count = recvmmsg(connection->fd, messages, wanted, MSG_DONTWAIT, NULL);

        if (count < 0 && errno == EINTR) {
            continue;
        }

        if (count < 0 && psr_http_quic_socket_gone(errno)) {
            psr_http_quic_socket_drop(connection);

            break;
        }

        if (count < 0 && !psr_http_quic_socket_drained(errno)) {
            psr_http_quic_network_refused(connection);
            received++;

            if (connection->failed || !psr_http_quic_socket_live(connection)) {
                break;
            }

            continue;
        }

        if (count <= 0) {
            break;
        }

        for (int slot = 0; slot < count; slot++) {
            each(connection, arena + (size_t) slot * PSR_HTTP_QUIC_SLOT, messages[slot].msg_len);
        }

        received += (size_t) count;

        if ((unsigned int) count < wanted || !psr_http_quic_socket_live(connection)) {
            break;
        }
    }
#else
    while (received < limit) {
        ssize_t length = recv(connection->fd, arena, PSR_HTTP_QUIC_SLOT, MSG_DONTWAIT);

        if (length < 0 && errno == EINTR) {
            continue;
        }

        if (length < 0 && psr_http_quic_socket_gone(errno)) {
            psr_http_quic_socket_drop(connection);

            break;
        }

        if (length < 0 && !psr_http_quic_socket_drained(errno)) {
            psr_http_quic_network_refused(connection);
            received++;

            if (connection->failed || !psr_http_quic_socket_live(connection)) {
                break;
            }

            continue;
        }

        if (length < 0) {
            break;
        }

        each(connection, arena, (size_t) length);
        received++;

        if (!psr_http_quic_socket_live(connection)) {
            break;
        }
    }
#endif

    return received;
}

void psr_http_quic_socket_close(psr_http_quic_connection *connection)
{
    if (psr_http_quic_socket_live(connection)) {
        zend_list_close(Z_RES(connection->socket));
    }

    connection->fd = -1;
}
