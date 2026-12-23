#ifdef HAVE_CONFIG_H
#  include <config.h>
#endif

#include "php.h"

#include "quic.h"

typedef struct {
    zend_object std;
} psr_http_quic_connection;

zend_class_entry *psr_http_quic_connection_ce;

static zend_object_handlers psr_http_quic_connection_handlers;

static zend_object *psr_http_quic_connection_create(zend_class_entry *ce)
{
    psr_http_quic_connection *connection = zend_object_alloc(sizeof(psr_http_quic_connection), ce);

    zend_object_std_init(&connection->std, ce);
    object_properties_init(&connection->std, ce);
    connection->std.handlers = &psr_http_quic_connection_handlers;

    return &connection->std;
}

void psr_http_quic_connection_init(zend_class_entry *ce)
{
    ce->create_object = psr_http_quic_connection_create;

    memcpy(&psr_http_quic_connection_handlers, zend_get_std_object_handlers(), sizeof(zend_object_handlers));
    psr_http_quic_connection_handlers.offset = offsetof(psr_http_quic_connection, std);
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
    HashTable *parameters;

    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_STR(host)
        Z_PARAM_LONG(port)
        Z_PARAM_STR(server_name)
        Z_PARAM_ARRAY_HT(alpn)
        Z_PARAM_ARRAY_HT(parameters)
    ZEND_PARSE_PARAMETERS_END();

    psr_http_quic_not_built("connect");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, socket)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("socket");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, nextTimer)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("nextTimer");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, process)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("process");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, established)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("established");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, answered)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("answered");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, alpn)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("alpn");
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

    psr_http_quic_not_built("close");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, closed)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("closed");
}

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, pendingCertificates)
{
    ZEND_PARSE_PARAMETERS_NONE();

    psr_http_quic_not_built("pendingCertificates");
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

    psr_http_quic_not_built("verdict");
}
