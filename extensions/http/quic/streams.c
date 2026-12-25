#ifdef HAVE_CONFIG_H
#  include <config.h>
#endif

#include "php.h"
#include "zend_exceptions.h"
#include "ext/spl/spl_exceptions.h"

#include <stdint.h>
#include <stdlib.h>
#include <string.h>

#include "quic.h"

#define PSR_HTTP_QUIC_BIDI 0
#define PSR_HTTP_QUIC_UNI 1
#define PSR_HTTP_QUIC_VECTORS 16
#define PSR_HTTP_QUIC_MINIMUM_SLOTS 16
#define PSR_HTTP_QUIC_PIECE_BYTES (16384 - sizeof(void *) - sizeof(size_t))
#define PSR_HTTP_QUIC_SPARE_PIECES 64
#define PSR_HTTP_QUIC_FINISHED "Stream " ZEND_LONG_FMT " is already finished; write to a new stream."
#define PSR_HTTP_QUIC_NOT_SENDABLE "Stream " ZEND_LONG_FMT " is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned."
#define PSR_HTTP_QUIC_NOT_RECEIVABLE "Stream " ZEND_LONG_FMT " is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned."
#define PSR_HTTP_QUIC_NOT_VARINT ZEND_LONG_FMT " cannot be a QUIC variable-length integer; keep it between 0 and 2^62 - 1."

typedef struct psr_http_quic_chunk psr_http_quic_chunk;

struct psr_http_quic_chunk {
    psr_http_quic_chunk *next;
    uint64_t offset;
    size_t length;
    uint8_t data[];
};

struct psr_http_quic_piece {
    psr_http_quic_piece *next;
    size_t length;
    uint8_t data[PSR_HTTP_QUIC_PIECE_BYTES];
};

struct psr_http_quic_stream {
    int64_t id;
    psr_http_quic_stream *previous;
    psr_http_quic_stream *next;
    bool pending;
    uint64_t skipped;
    psr_http_quic_chunk *head;
    psr_http_quic_chunk *tail;
    psr_http_quic_chunk *cursor;
    uint64_t written;
    uint64_t sent;
    uint64_t acked;
    bool fin;
    bool fin_sent;
    bool send_reset;
    bool stop_received;
    uint64_t stop_code;
    psr_http_quic_piece *first;
    psr_http_quic_piece *last;
    size_t buffered;
    uint64_t window;
    uint64_t received;
    bool fin_received;
    bool reset_received;
    bool reset_seen;
    uint64_t reset_code;
    uint64_t reset_final_size;
    bool stopped;
    bool listed;
    bool closed;
};

static inline bool psr_http_quic_local(int64_t id)
{
    return (id & 1) == 0;
}

static inline int psr_http_quic_type(int64_t id)
{
    return (int) ((id >> 1) & 1);
}

static inline bool psr_http_quic_receivable(const psr_http_quic_stream *stream)
{
    return !psr_http_quic_local(stream->id) || psr_http_quic_type(stream->id) == PSR_HTTP_QUIC_BIDI;
}

static size_t psr_http_quic_slot(size_t capacity, int64_t id)
{
    return (size_t) (((uint64_t) id * UINT64_C(0x9E3779B97F4A7C15)) >> 32) & (capacity - 1);
}

static void psr_http_quic_place(psr_http_quic_stream **slots, size_t capacity, psr_http_quic_stream *stream)
{
    size_t index = psr_http_quic_slot(capacity, stream->id);

    while (slots[index] != NULL) {
        index = (index + 1) & (capacity - 1);
    }

    slots[index] = stream;
}

static bool psr_http_quic_resize(psr_http_quic_streams *streams, size_t capacity)
{
    psr_http_quic_stream **slots = calloc(capacity, sizeof(*slots));

    if (slots == NULL) {
        return false;
    }

    for (size_t index = 0; index < streams->capacity; index++) {
        if (streams->slots[index] != NULL) {
            psr_http_quic_place(slots, capacity, streams->slots[index]);
        }
    }

    free(streams->slots);
    streams->slots = slots;
    streams->capacity = capacity;

    return true;
}

static bool psr_http_quic_reserve(psr_http_quic_streams *streams, size_t count)
{
    size_t capacity = streams->capacity == 0 ? PSR_HTTP_QUIC_MINIMUM_SLOTS : streams->capacity;

    if (count > SIZE_MAX / 2 - streams->count) {
        return false;
    }

    while (capacity < 2 * (streams->count + count)) {
        if (capacity > SIZE_MAX / 2 / sizeof(psr_http_quic_stream *)) {
            return false;
        }

        capacity *= 2;
    }

    return capacity == streams->capacity || psr_http_quic_resize(streams, capacity);
}

static psr_http_quic_stream *psr_http_quic_find(const psr_http_quic_streams *streams, int64_t id)
{
    if (streams->capacity == 0) {
        return NULL;
    }

    for (size_t index = psr_http_quic_slot(streams->capacity, id); streams->slots[index] != NULL; index = (index + 1) & (streams->capacity - 1)) {
        if (streams->slots[index]->id == id) {
            return streams->slots[index];
        }
    }

    return NULL;
}

static void psr_http_quic_forget(psr_http_quic_streams *streams, int64_t id)
{
    size_t mask = streams->capacity - 1;
    size_t hole = psr_http_quic_slot(streams->capacity, id);

    while (streams->slots[hole]->id != id) {
        hole = (hole + 1) & mask;
    }

    streams->slots[hole] = NULL;
    streams->count--;

    for (size_t next = (hole + 1) & mask; streams->slots[next] != NULL; next = (next + 1) & mask) {
        size_t home = psr_http_quic_slot(streams->capacity, streams->slots[next]->id);

        if (((next - home) & mask) >= ((next - hole) & mask)) {
            streams->slots[hole] = streams->slots[next];
            streams->slots[next] = NULL;
            hole = next;
        }
    }

    if (streams->capacity > PSR_HTTP_QUIC_MINIMUM_SLOTS && streams->count * 8 < streams->capacity) {
        psr_http_quic_resize(streams, streams->capacity / 2);
    }
}

static void psr_http_quic_unqueue(psr_http_quic_streams *streams, psr_http_quic_stream *stream)
{
    if (!stream->pending) {
        return;
    }

    if (stream->previous != NULL) {
        stream->previous->next = stream->next;
    } else {
        streams->pending_head = stream->next;
    }

    if (stream->next != NULL) {
        stream->next->previous = stream->previous;
    } else {
        streams->pending_tail = stream->previous;
    }

    stream->previous = NULL;
    stream->next = NULL;
    stream->pending = false;
}

static void psr_http_quic_enqueue(psr_http_quic_streams *streams, psr_http_quic_stream *stream)
{
    psr_http_quic_unqueue(streams, stream);
    stream->previous = streams->pending_tail;

    if (streams->pending_tail != NULL) {
        streams->pending_tail->next = stream;
    } else {
        streams->pending_head = stream;
    }

    streams->pending_tail = stream;
    stream->pending = true;
}

static bool psr_http_quic_wants_sending(const psr_http_quic_stream *stream)
{
    return !stream->send_reset && !stream->closed && (stream->sent < stream->written || (stream->fin && !stream->fin_sent));
}

static void psr_http_quic_release_chunks(psr_http_quic_streams *streams, psr_http_quic_stream *stream)
{
    while (stream->head != NULL) {
        psr_http_quic_chunk *next = stream->head->next;

        streams->held -= stream->head->length;
        free(stream->head);
        stream->head = next;
    }

    stream->tail = NULL;
    stream->cursor = NULL;
}

static void psr_http_quic_drop_unsent(psr_http_quic_streams *streams, psr_http_quic_stream *stream)
{
    psr_http_quic_chunk *last = NULL;
    psr_http_quic_chunk *chunk = stream->head;

    streams->unsent -= stream->written - stream->sent;
    stream->written = stream->sent;
    stream->cursor = NULL;

    while (chunk != NULL && chunk->offset < stream->sent) {
        last = chunk;
        chunk = chunk->next;
    }

    if (last == NULL) {
        stream->head = NULL;
    } else {
        if (stream->sent - last->offset < last->length) {
            streams->held -= last->length - (size_t) (stream->sent - last->offset);
            last->length = (size_t) (stream->sent - last->offset);
        }

        last->next = NULL;
    }

    stream->tail = last;

    while (chunk != NULL) {
        psr_http_quic_chunk *next = chunk->next;

        streams->held -= chunk->length;
        free(chunk);
        chunk = next;
    }

    psr_http_quic_unqueue(streams, stream);
}

static psr_http_quic_piece *psr_http_quic_take_piece(psr_http_quic_streams *streams)
{
    psr_http_quic_piece *piece = streams->spare;

    if (piece != NULL) {
        streams->spare = piece->next;
        streams->spare_count--;
    } else {
        piece = malloc(sizeof(*piece));

        if (piece == NULL) {
            return NULL;
        }
    }

    piece->next = NULL;
    piece->length = 0;

    return piece;
}

static void psr_http_quic_give_back_pieces(psr_http_quic_streams *streams, psr_http_quic_stream *stream)
{
    while (stream->first != NULL) {
        psr_http_quic_piece *next = stream->first->next;

        if (streams->spare_count < PSR_HTTP_QUIC_SPARE_PIECES) {
            stream->first->next = streams->spare;
            streams->spare = stream->first;
            streams->spare_count++;
        } else {
            free(stream->first);
        }

        stream->first = next;
    }

    stream->last = NULL;
    stream->buffered = 0;
}

static void psr_http_quic_free_pieces(psr_http_quic_piece *piece)
{
    while (piece != NULL) {
        psr_http_quic_piece *next = piece->next;

        free(piece);
        piece = next;
    }
}

static void psr_http_quic_discard(psr_http_quic_streams *streams, psr_http_quic_stream *stream)
{
    streams->owed_credit += stream->buffered;
    psr_http_quic_give_back_pieces(streams, stream);
}

static bool psr_http_quic_receive_finished(const psr_http_quic_stream *stream)
{
    if (stream->reset_received) {
        return true;
    }

    if (stream->stopped) {
        return stream->fin_received || stream->closed;
    }

    return stream->fin_received && stream->buffered == 0;
}

static bool psr_http_quic_receive_done(const psr_http_quic_stream *stream)
{
    return psr_http_quic_receive_finished(stream) && (!stream->reset_received || stream->reset_seen || stream->stopped);
}

static void psr_http_quic_destroy(psr_http_quic_streams *streams, psr_http_quic_stream *stream)
{
    psr_http_quic_release_chunks(streams, stream);
    psr_http_quic_free_pieces(stream->first);
    free(stream);
}

static void psr_http_quic_maybe_free(psr_http_quic_streams *streams, psr_http_quic_stream *stream)
{
    if (!stream->closed || (psr_http_quic_receivable(stream) && !psr_http_quic_receive_done(stream)) || (!psr_http_quic_local(stream->id) && !stream->listed)) {
        return;
    }

    if (!psr_http_quic_local(stream->id)) {
        streams->owed_streams[psr_http_quic_type(stream->id)]++;
    }

    psr_http_quic_unqueue(streams, stream);
    psr_http_quic_forget(streams, stream->id);
    psr_http_quic_destroy(streams, stream);
}

static psr_http_quic_stream *psr_http_quic_create(psr_http_quic_streams *streams, int64_t id, uint64_t window)
{
    psr_http_quic_stream *stream = calloc(1, sizeof(*stream));

    if (stream == NULL) {
        return NULL;
    }

    stream->id = id;
    stream->window = window;
    psr_http_quic_place(streams->slots, streams->capacity, stream);
    streams->count++;

    return stream;
}

static ZEND_COLD ZEND_NORETURN void psr_http_quic_out_of_memory(void)
{
    zend_error_noreturn(E_ERROR, "psr_http ran out of memory for QUIC stream state");
}

static void *psr_http_quic_allocate(size_t size)
{
    void *memory = malloc(size);

    if (memory == NULL) {
        psr_http_quic_out_of_memory();
    }

    return memory;
}

void psr_http_quic_streams_init(psr_http_quic_connection *connection, const ngtcp2_transport_params *parameters)
{
    psr_http_quic_streams *streams = &connection->streams;

    streams->local_window = parameters->initial_max_stream_data_bidi_local;
    streams->remote_window[PSR_HTTP_QUIC_BIDI] = parameters->initial_max_stream_data_bidi_remote;
    streams->remote_window[PSR_HTTP_QUIC_UNI] = parameters->initial_max_stream_data_uni;
    streams->granted[PSR_HTTP_QUIC_BIDI] = parameters->initial_max_streams_bidi;
    streams->granted[PSR_HTTP_QUIC_UNI] = parameters->initial_max_streams_uni;
}

void psr_http_quic_streams_free(psr_http_quic_connection *connection)
{
    psr_http_quic_streams *streams = &connection->streams;

    for (size_t index = 0; index < streams->capacity; index++) {
        if (streams->slots[index] != NULL) {
            psr_http_quic_destroy(streams, streams->slots[index]);
        }
    }

    free(streams->slots);
    free(streams->incoming);
    psr_http_quic_free_pieces(streams->spare);
    memset(streams, 0, sizeof(*streams));
}

static psr_http_quic_connection *psr_http_quic_owner(void *user_data)
{
    return user_data;
}

static int psr_http_quic_stream_open(ngtcp2_conn *conn, int64_t id, void *user_data)
{
    psr_http_quic_streams *streams = &psr_http_quic_owner(user_data)->streams;
    (void) conn;

    if (id < 0 || psr_http_quic_local(id)) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }

    int type = psr_http_quic_type(id);
    uint64_t index = (uint64_t) id >> 2;

    if (index < streams->accepted[type]) {
        return psr_http_quic_find(streams, id) != NULL ? 0 : NGTCP2_ERR_CALLBACK_FAILURE;
    }

    if (index >= streams->granted[type] || index - streams->accepted[type] >= SIZE_MAX / sizeof(int64_t) - streams->incoming_count) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }

    size_t opening = (size_t) (index - streams->accepted[type]) + 1;

    if (!psr_http_quic_reserve(streams, opening)) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }

    if (streams->incoming_count + opening > streams->incoming_capacity) {
        size_t capacity = MAX(streams->incoming_count + opening, MAX(streams->incoming_capacity * 2, (size_t) PSR_HTTP_QUIC_MINIMUM_SLOTS));
        int64_t *incoming = capacity > SIZE_MAX / sizeof(int64_t) ? NULL : realloc(streams->incoming, capacity * sizeof(int64_t));

        if (incoming == NULL) {
            return NGTCP2_ERR_CALLBACK_FAILURE;
        }

        streams->incoming = incoming;
        streams->incoming_capacity = capacity;
    }

    for (uint64_t next = streams->accepted[type]; next <= index; next++) {
        int64_t opened = (int64_t) (next << 2) | (int64_t) (type << 1) | 1;

        if (psr_http_quic_create(streams, opened, streams->remote_window[type]) == NULL) {
            return NGTCP2_ERR_CALLBACK_FAILURE;
        }

        streams->incoming[streams->incoming_count++] = opened;
        streams->accepted[type] = next + 1;
    }

    return 0;
}

static int psr_http_quic_recv_stream_data(ngtcp2_conn *conn, uint32_t flags, int64_t id, uint64_t offset, const uint8_t *data, size_t length, void *user_data, void *stream_user_data)
{
    psr_http_quic_streams *streams = &psr_http_quic_owner(user_data)->streams;
    psr_http_quic_stream *stream = psr_http_quic_find(streams, id);
    (void) conn;
    (void) stream_user_data;

    if (stream == NULL || !psr_http_quic_receivable(stream) || offset != stream->received || length > NGTCP2_MAX_VARINT - offset) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }

    if (stream->stopped || stream->reset_received) {
        streams->owed_credit += length;
    } else {
        if ((uint64_t) length > stream->window - stream->buffered) {
            return NGTCP2_ERR_CALLBACK_FAILURE;
        }

        const uint8_t *cursor = data;
        size_t left = length;

        while (left > 0) {
            if (stream->last == NULL || stream->last->length == PSR_HTTP_QUIC_PIECE_BYTES) {
                psr_http_quic_piece *piece = psr_http_quic_take_piece(streams);

                if (piece == NULL) {
                    return NGTCP2_ERR_CALLBACK_FAILURE;
                }

                if (stream->last != NULL) {
                    stream->last->next = piece;
                } else {
                    stream->first = piece;
                }

                stream->last = piece;
            }

            size_t copied = MIN(left, PSR_HTTP_QUIC_PIECE_BYTES - stream->last->length);

            memcpy(stream->last->data + stream->last->length, cursor, copied);
            stream->last->length += copied;
            stream->buffered += copied;
            cursor += copied;
            left -= copied;
        }
    }

    stream->received = offset + length;

    if (flags & NGTCP2_STREAM_DATA_FLAG_FIN) {
        stream->fin_received = true;
    }

    return 0;
}

static int psr_http_quic_stream_reset(ngtcp2_conn *conn, int64_t id, uint64_t final_size, uint64_t code, void *user_data, void *stream_user_data)
{
    psr_http_quic_streams *streams = &psr_http_quic_owner(user_data)->streams;
    psr_http_quic_stream *stream = psr_http_quic_find(streams, id);
    (void) conn;
    (void) stream_user_data;

    if (stream == NULL || !psr_http_quic_receivable(stream)) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }

    if (stream->fin_received || psr_http_quic_receive_finished(stream)) {
        return 0;
    }

    stream->reset_received = true;
    stream->reset_code = code;
    stream->reset_final_size = final_size;
    psr_http_quic_discard(streams, stream);

    return 0;
}

static int psr_http_quic_recv_stop_sending(ngtcp2_conn *conn, int64_t id, uint64_t code, void *user_data, void *stream_user_data)
{
    psr_http_quic_streams *streams = &psr_http_quic_owner(user_data)->streams;
    psr_http_quic_stream *stream = psr_http_quic_find(streams, id);
    (void) conn;
    (void) stream_user_data;

    if (stream == NULL) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }

    if (!stream->stop_received) {
        stream->stop_received = true;
        stream->stop_code = code;
    }

    if (!stream->send_reset && !(stream->fin && stream->acked == stream->written)) {
        stream->send_reset = true;
        psr_http_quic_drop_unsent(streams, stream);
    }

    return 0;
}

static int psr_http_quic_acked_stream_data(ngtcp2_conn *conn, int64_t id, uint64_t offset, uint64_t length, void *user_data, void *stream_user_data)
{
    psr_http_quic_streams *streams = &psr_http_quic_owner(user_data)->streams;
    psr_http_quic_stream *stream = psr_http_quic_find(streams, id);
    (void) conn;
    (void) stream_user_data;

    if (stream == NULL || offset != stream->acked || offset > stream->sent || length > stream->sent - offset) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }

    stream->acked = offset + length;

    while (stream->head != NULL && stream->head != stream->cursor && stream->head->offset + stream->head->length <= stream->acked) {
        psr_http_quic_chunk *next = stream->head->next;

        streams->held -= stream->head->length;
        free(stream->head);
        stream->head = next;
    }

    if (stream->head == NULL) {
        stream->tail = NULL;
    }

    return 0;
}

static int psr_http_quic_stream_close(ngtcp2_conn *conn, uint32_t flags, int64_t id, uint64_t code, void *user_data, void *stream_user_data)
{
    psr_http_quic_streams *streams = &psr_http_quic_owner(user_data)->streams;
    psr_http_quic_stream *stream = psr_http_quic_find(streams, id);
    (void) conn;
    (void) flags;
    (void) code;
    (void) stream_user_data;

    if (stream == NULL) {
        return 0;
    }

    psr_http_quic_drop_unsent(streams, stream);
    psr_http_quic_release_chunks(streams, stream);
    stream->closed = true;
    psr_http_quic_maybe_free(streams, stream);

    return 0;
}

void psr_http_quic_streams_callbacks(ngtcp2_callbacks *callbacks)
{
    callbacks->stream_open = psr_http_quic_stream_open;
    callbacks->recv_stream_data = psr_http_quic_recv_stream_data;
    callbacks->stream_reset = psr_http_quic_stream_reset;
    callbacks->recv_stop_sending = psr_http_quic_recv_stop_sending;
    callbacks->acked_stream_data_offset = psr_http_quic_acked_stream_data;
    callbacks->stream_close = psr_http_quic_stream_close;
}

void psr_http_quic_streams_settle(psr_http_quic_connection *connection)
{
    psr_http_quic_streams *streams = &connection->streams;

    if (streams->owed_credit > 0) {
        ngtcp2_conn_extend_max_offset(connection->conn, streams->owed_credit);
        streams->owed_credit = 0;
    }

    if (streams->owed_streams[PSR_HTTP_QUIC_BIDI] > 0) {
        ngtcp2_conn_extend_max_streams_bidi(connection->conn, (size_t) streams->owed_streams[PSR_HTTP_QUIC_BIDI]);
        streams->granted[PSR_HTTP_QUIC_BIDI] += streams->owed_streams[PSR_HTTP_QUIC_BIDI];
        streams->owed_streams[PSR_HTTP_QUIC_BIDI] = 0;
    }

    if (streams->owed_streams[PSR_HTTP_QUIC_UNI] > 0) {
        ngtcp2_conn_extend_max_streams_uni(connection->conn, (size_t) streams->owed_streams[PSR_HTTP_QUIC_UNI]);
        streams->granted[PSR_HTTP_QUIC_UNI] += streams->owed_streams[PSR_HTTP_QUIC_UNI];
        streams->owed_streams[PSR_HTTP_QUIC_UNI] = 0;
    }
}

static size_t psr_http_quic_vectors(const psr_http_quic_stream *stream, ngtcp2_vec *vectors, uint64_t *total)
{
    size_t count = 0;
    uint64_t offset = stream->sent;

    *total = 0;

    for (const psr_http_quic_chunk *chunk = stream->cursor; chunk != NULL && count < PSR_HTTP_QUIC_VECTORS; chunk = chunk->next) {
        size_t skip = (size_t) (offset - chunk->offset);

        vectors[count].base = (uint8_t *) chunk->data + skip;
        vectors[count].len = chunk->length - skip;
        *total += vectors[count].len;
        offset += vectors[count].len;
        count++;
    }

    return count;
}

static void psr_http_quic_advance(psr_http_quic_streams *streams, psr_http_quic_stream *stream, uint64_t accepted, bool fin)
{
    stream->sent += accepted;
    streams->unsent -= accepted;

    while (stream->cursor != NULL && stream->cursor->offset + stream->cursor->length <= stream->sent) {
        stream->cursor = stream->cursor->next;
    }

    if (fin && stream->sent == stream->written) {
        stream->fin_sent = true;
    }

    if (!psr_http_quic_wants_sending(stream)) {
        psr_http_quic_unqueue(streams, stream);
    } else if (accepted > 0) {
        psr_http_quic_enqueue(streams, stream);
    }
}

ngtcp2_ssize psr_http_quic_streams_write(psr_http_quic_connection *connection, ngtcp2_path *path, ngtcp2_pkt_info *info, uint8_t *buffer, size_t length, ngtcp2_tstamp now)
{
    psr_http_quic_streams *streams = &connection->streams;
    uint64_t generation = ++streams->generation;

    for (;;) {
        psr_http_quic_stream *stream = streams->pending_head;

        while (stream != NULL && stream->skipped == generation) {
            stream = stream->next;
        }

        ngtcp2_vec vectors[PSR_HTTP_QUIC_VECTORS];
        size_t count = 0;
        uint64_t total = 0;
        uint32_t flags = NGTCP2_WRITE_STREAM_FLAG_NONE;
        int64_t id = -1;

        if (stream != NULL) {
            id = stream->id;
            count = psr_http_quic_vectors(stream, vectors, &total);
            flags = NGTCP2_WRITE_STREAM_FLAG_MORE;

            if (stream->fin && stream->sent + total == stream->written) {
                flags |= NGTCP2_WRITE_STREAM_FLAG_FIN;
            }
        }

        ngtcp2_ssize accepted = -1;
        ngtcp2_ssize written = ngtcp2_conn_writev_stream(connection->conn, path, info, buffer, length, &accepted, flags, id, count == 0 ? NULL : vectors, count, now);

        if (stream == NULL) {
            return written;
        }

        bool finishing = !stream->fin_sent;

        if (accepted >= 0) {
            psr_http_quic_advance(streams, stream, (uint64_t) accepted, (flags & NGTCP2_WRITE_STREAM_FLAG_FIN) != 0);
        }

        if (written == NGTCP2_ERR_WRITE_MORE) {
            if (accepted <= 0 && finishing == !stream->fin_sent) {
                stream->skipped = generation;
            }

            continue;
        }

        if (written == NGTCP2_ERR_STREAM_DATA_BLOCKED) {
            stream->skipped = generation;

            continue;
        }

        if (written == NGTCP2_ERR_STREAM_SHUT_WR || written == NGTCP2_ERR_STREAM_NOT_FOUND) {
            psr_http_quic_drop_unsent(streams, stream);

            continue;
        }

        return written;
    }
}

static bool psr_http_quic_varint(zend_long value)
{
    if (value < 0 || (uint64_t) value > NGTCP2_MAX_VARINT) {
        zend_throw_exception_ex(spl_ce_LogicException, 0, PSR_HTTP_QUIC_NOT_VARINT, value);

        return false;
    }

    return true;
}

static bool psr_http_quic_send_side(psr_http_quic_connection *connection, zend_long id, psr_http_quic_stream **stream)
{
    psr_http_quic_streams *streams = &connection->streams;
    int type = psr_http_quic_type(id);
    zend_long index = id >> 2;
    bool usable = psr_http_quic_local(id)
        ? index < (zend_long) streams->opened[type]
        : type == PSR_HTTP_QUIC_BIDI && index < (zend_long) streams->accepted[type];

    if (!usable) {
        zend_throw_exception_ex(spl_ce_LogicException, 0, PSR_HTTP_QUIC_NOT_SENDABLE, id);

        return false;
    }

    *stream = psr_http_quic_find(streams, id);

    return true;
}

static bool psr_http_quic_receive_side(psr_http_quic_connection *connection, zend_long id, psr_http_quic_stream **stream, bool *known)
{
    psr_http_quic_streams *streams = &connection->streams;
    int type = psr_http_quic_type(id);
    zend_long index = id >> 2;

    if (psr_http_quic_local(id)) {
        if (type == PSR_HTTP_QUIC_UNI || index >= (zend_long) streams->opened[type]) {
            zend_throw_exception_ex(spl_ce_LogicException, 0, PSR_HTTP_QUIC_NOT_RECEIVABLE, id);

            return false;
        }

        *known = true;
    } else {
        *known = index < (zend_long) streams->accepted[type];
    }

    *stream = *known ? psr_http_quic_find(streams, id) : NULL;

    return true;
}

static bool psr_http_quic_receiving_failed(psr_http_quic_connection *connection)
{
    return connection->failed && !connection->serving && psr_http_quic_rethrow(connection);
}

static void psr_http_quic_open(INTERNAL_FUNCTION_PARAMETERS, int type)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_streams *streams = &connection->streams;

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    int64_t id = -1;

    if (psr_http_quic_established(connection)) {
        if (!psr_http_quic_reserve(streams, 1)) {
            psr_http_quic_out_of_memory();
        }

        int opened = type == PSR_HTTP_QUIC_BIDI ? ngtcp2_conn_open_bidi_stream(connection->conn, &id, NULL) : ngtcp2_conn_open_uni_stream(connection->conn, &id, NULL);

        if (opened == 0) {
            if (psr_http_quic_create(streams, id, type == PSR_HTTP_QUIC_BIDI ? streams->local_window : 0) == NULL) {
                psr_http_quic_out_of_memory();
            }

            streams->opened[type] = ((uint64_t) id >> 2) + 1;
        } else {
            id = -1;

            if (opened != NGTCP2_ERR_STREAM_ID_BLOCKED) {
                psr_http_quic_engine_error(connection, opened);
            }
        }
    }

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    if (id < 0) {
        RETURN_NULL();
    }

    RETURN_LONG((zend_long) id);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, openBidirectional)
{
    psr_http_quic_open(INTERNAL_FUNCTION_PARAM_PASSTHRU, PSR_HTTP_QUIC_BIDI);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, openUnidirectional)
{
    psr_http_quic_open(INTERNAL_FUNCTION_PARAM_PASSTHRU, PSR_HTTP_QUIC_UNI);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, availableBidirectional)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    if (!psr_http_quic_established(connection)) {
        RETURN_LONG(0);
    }

    uint64_t left = ngtcp2_conn_get_streams_bidi_left2(connection->conn);

    RETURN_LONG(left > (uint64_t) ZEND_LONG_MAX ? ZEND_LONG_MAX : (zend_long) left);
}

static uint64_t psr_http_quic_writable(psr_http_quic_connection *connection, const psr_http_quic_stream *stream)
{
    if (stream == NULL || stream->send_reset || stream->fin || stream->closed) {
        return 0;
    }

    uint64_t unsent = stream->written - stream->sent;
    uint64_t stream_left = ngtcp2_conn_get_max_stream_data_left2(connection->conn, stream->id);
    uint64_t connection_left = ngtcp2_conn_get_max_data_left2(connection->conn);
    uint64_t own = stream_left > unsent ? stream_left - unsent : 0;
    uint64_t shared = connection_left > connection->streams.unsent ? connection_left - connection->streams.unsent : 0;
    uint64_t room = PSR_HTTP_QUIC_SEND_BUFFER > connection->streams.held ? PSR_HTTP_QUIC_SEND_BUFFER - connection->streams.held : 0;

    return MIN(MIN(own, shared), room);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, write)
{
    zend_long id;
    zend_string *bytes;
    bool fin = false;

    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_LONG(id)
        Z_PARAM_STR(bytes)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(fin)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_streams *streams = &connection->streams;
    psr_http_quic_stream *stream;

    if (psr_http_quic_rethrow(connection) || !psr_http_quic_send_side(connection, id, &stream)) {
        RETURN_THROWS();
    }

    if (stream == NULL || stream->send_reset) {
        RETURN_LONG(0);
    }

    if (stream->fin) {
        zend_throw_exception_ex(spl_ce_LogicException, 0, PSR_HTTP_QUIC_FINISHED, id);
        RETURN_THROWS();
    }

    size_t accepted = (size_t) MIN((uint64_t) ZSTR_LEN(bytes), psr_http_quic_writable(connection, stream));

    if (accepted > 0) {
        if (accepted > SIZE_MAX - sizeof(psr_http_quic_chunk)) {
            psr_http_quic_out_of_memory();
        }

        psr_http_quic_chunk *chunk = psr_http_quic_allocate(sizeof(psr_http_quic_chunk) + accepted);

        chunk->next = NULL;
        chunk->offset = stream->written;
        chunk->length = accepted;
        memcpy(chunk->data, ZSTR_VAL(bytes), accepted);

        if (stream->tail != NULL) {
            stream->tail->next = chunk;
        } else {
            stream->head = chunk;
        }

        stream->tail = chunk;

        if (stream->cursor == NULL) {
            stream->cursor = chunk;
        }

        stream->written += accepted;
        streams->unsent += accepted;
        streams->held += accepted;
    }

    if (fin && accepted == ZSTR_LEN(bytes)) {
        stream->fin = true;
    }

    if (psr_http_quic_wants_sending(stream) && !stream->pending) {
        psr_http_quic_enqueue(streams, stream);
    }

    psr_http_quic_flush(connection);

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    RETURN_LONG((zend_long) accepted);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, writable)
{
    zend_long id;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(id)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_stream *stream;

    if (psr_http_quic_rethrow(connection) || !psr_http_quic_send_side(connection, id, &stream)) {
        RETURN_THROWS();
    }

    uint64_t writable = psr_http_quic_writable(connection, stream);

    RETURN_LONG(writable > (uint64_t) ZEND_LONG_MAX ? ZEND_LONG_MAX : (zend_long) writable);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, read)
{
    zend_long id;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(id)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_streams *streams = &connection->streams;
    psr_http_quic_stream *stream;
    bool known;

    if (psr_http_quic_receiving_failed(connection) || !psr_http_quic_receive_side(connection, id, &stream, &known)) {
        RETURN_THROWS();
    }

    zend_string *bytes = ZSTR_EMPTY_ALLOC();
    bool finished = known;

    if (stream != NULL) {
        if (stream->reset_received) {
            stream->reset_seen = true;
        } else if (!stream->stopped && stream->buffered > 0) {
            size_t length = stream->buffered;
            char *out;

            bytes = zend_string_alloc(length, false);
            out = ZSTR_VAL(bytes);

            for (const psr_http_quic_piece *piece = stream->first; piece != NULL; piece = piece->next) {
                memcpy(out, piece->data, piece->length);
                out += piece->length;
            }

            *out = '\0';
            psr_http_quic_give_back_pieces(streams, stream);

            if (!connection->failed) {
                if (!stream->closed) {
                    ngtcp2_conn_extend_max_stream_offset(connection->conn, stream->id, (uint64_t) length);
                }

                ngtcp2_conn_extend_max_offset(connection->conn, (uint64_t) length);
            }
        }

        finished = psr_http_quic_receive_finished(stream);
        psr_http_quic_maybe_free(streams, stream);
    }

    if (ZSTR_LEN(bytes) == 0 && !finished && psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    psr_http_quic_flush(connection);

    RETURN_STR(bytes);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, finished)
{
    zend_long id;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(id)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_stream *stream;
    bool known;

    if (psr_http_quic_receiving_failed(connection) || !psr_http_quic_receive_side(connection, id, &stream, &known)) {
        RETURN_THROWS();
    }

    RETURN_BOOL(known && (stream == NULL || psr_http_quic_receive_finished(stream)));
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, incoming)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_streams *streams = &connection->streams;

    if (psr_http_quic_receiving_failed(connection)) {
        RETURN_THROWS();
    }

    array_init_size(return_value, (uint32_t) MIN(streams->incoming_count, (size_t) UINT32_MAX));

    for (size_t index = 0; index < streams->incoming_count; index++) {
        add_next_index_long(return_value, (zend_long) streams->incoming[index]);
    }

    size_t count = streams->incoming_count;

    streams->incoming_count = 0;

    for (size_t index = 0; index < count; index++) {
        psr_http_quic_stream *stream = psr_http_quic_find(streams, streams->incoming[index]);

        if (stream != NULL) {
            stream->listed = true;
            psr_http_quic_maybe_free(streams, stream);
        }
    }

    if (!connection->failed) {
        psr_http_quic_flush(connection);
    }
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, resetReceived)
{
    zend_long id;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(id)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_stream *stream;
    bool known;

    if (psr_http_quic_receiving_failed(connection) || !psr_http_quic_receive_side(connection, id, &stream, &known)) {
        RETURN_THROWS();
    }

    if (stream == NULL || !stream->reset_received) {
        RETURN_NULL();
    }

    RETURN_LONG((zend_long) stream->reset_code);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, resetFinalSize)
{
    zend_long id;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(id)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_stream *stream;
    bool known;

    if (psr_http_quic_receiving_failed(connection) || !psr_http_quic_receive_side(connection, id, &stream, &known)) {
        RETURN_THROWS();
    }

    if (stream == NULL || !stream->reset_received) {
        RETURN_NULL();
    }

    RETURN_LONG((zend_long) stream->reset_final_size);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, stopReceived)
{
    zend_long id;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(id)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }

    psr_http_quic_stream *stream = psr_http_quic_find(&connection->streams, (int64_t) id);

    if (stream == NULL || !stream->stop_received) {
        RETURN_NULL();
    }

    RETURN_LONG((zend_long) stream->stop_code);
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, reset)
{
    zend_long id;
    zend_long code;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(id)
        Z_PARAM_LONG(code)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_stream *stream;

    if (psr_http_quic_rethrow(connection) || !psr_http_quic_send_side(connection, id, &stream) || !psr_http_quic_varint(code)) {
        RETURN_THROWS();
    }

    if (stream != NULL && !stream->send_reset && !stream->closed) {
        if (!(stream->fin && stream->acked == stream->written)) {
            stream->send_reset = true;
            psr_http_quic_drop_unsent(&connection->streams, stream);
        }

        int shut = ngtcp2_conn_shutdown_stream_write(connection->conn, 0, stream->id, (uint64_t) code);

        if (shut != 0) {
            psr_http_quic_engine_error(connection, shut);
        }
    }

    psr_http_quic_flush(connection);

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, stop)
{
    zend_long id;
    zend_long code;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(id)
        Z_PARAM_LONG(code)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_connection *connection = PSR_HTTP_QUIC_THIS();
    psr_http_quic_streams *streams = &connection->streams;
    psr_http_quic_stream *stream;
    bool known;

    if (psr_http_quic_rethrow(connection) || !psr_http_quic_receive_side(connection, id, &stream, &known) || !psr_http_quic_varint(code)) {
        RETURN_THROWS();
    }

    if (stream != NULL && !stream->stopped) {
        stream->stopped = true;
        psr_http_quic_discard(streams, stream);

        if (!stream->reset_received && !stream->closed) {
            int shut = ngtcp2_conn_shutdown_stream_read(connection->conn, 0, stream->id, (uint64_t) code);

            if (shut != 0) {
                psr_http_quic_engine_error(connection, shut);
            }
        }

        psr_http_quic_maybe_free(streams, stream);
    }

    psr_http_quic_flush(connection);

    if (psr_http_quic_rethrow(connection)) {
        RETURN_THROWS();
    }
}
