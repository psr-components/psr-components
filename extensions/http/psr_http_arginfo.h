/* This is a generated file, edit the .stub.php file instead.
 * Stub hash: fd902031794c62db51fd70b9186dc1684577f662 */

ZEND_BEGIN_ARG_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection___construct, 0, 0, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_connect, 0, 5, PsrComponents\\Http\\Ext\\Quic\\Connection, 0)
	ZEND_ARG_TYPE_INFO(0, host, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, port, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, serverName, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, alpn, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, parameters, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

#define arginfo_class_PsrComponents_Http_Ext_Quic_Connection_socket arginfo_class_PsrComponents_Http_Ext_Quic_Connection___construct

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_nextTimer, 0, 0, IS_DOUBLE, 1)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_process, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_established, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

#define arginfo_class_PsrComponents_Http_Ext_Quic_Connection_answered arginfo_class_PsrComponents_Http_Ext_Quic_Connection_established

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_alpn, 0, 0, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_openBidirectional, 0, 0, IS_LONG, 1)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_availableBidirectional, 0, 0, IS_LONG, 0)
ZEND_END_ARG_INFO()

#define arginfo_class_PsrComponents_Http_Ext_Quic_Connection_openUnidirectional arginfo_class_PsrComponents_Http_Ext_Quic_Connection_openBidirectional

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_write, 0, 2, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, stream, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, bytes, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, fin, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_writable, 0, 1, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, stream, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_read, 0, 1, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, stream, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_finished, 0, 1, _IS_BOOL, 0)
	ZEND_ARG_TYPE_INFO(0, stream, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_incoming, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_resetReceived, 0, 1, IS_LONG, 1)
	ZEND_ARG_TYPE_INFO(0, stream, IS_LONG, 0)
ZEND_END_ARG_INFO()

#define arginfo_class_PsrComponents_Http_Ext_Quic_Connection_resetFinalSize arginfo_class_PsrComponents_Http_Ext_Quic_Connection_resetReceived

#define arginfo_class_PsrComponents_Http_Ext_Quic_Connection_stopReceived arginfo_class_PsrComponents_Http_Ext_Quic_Connection_resetReceived

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_reset, 0, 2, IS_VOID, 0)
	ZEND_ARG_TYPE_INFO(0, stream, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, code, IS_LONG, 0)
ZEND_END_ARG_INFO()

#define arginfo_class_PsrComponents_Http_Ext_Quic_Connection_stop arginfo_class_PsrComponents_Http_Ext_Quic_Connection_reset

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_keepAlive, 0, 1, IS_VOID, 0)
	ZEND_ARG_TYPE_INFO(0, on, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_close, 0, 1, IS_VOID, 0)
	ZEND_ARG_TYPE_INFO(0, code, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, reason, IS_STRING, 0, "\'\'")
ZEND_END_ARG_INFO()

#define arginfo_class_PsrComponents_Http_Ext_Quic_Connection_closed arginfo_class_PsrComponents_Http_Ext_Quic_Connection_established

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_pendingCertificates, 0, 0, IS_ARRAY, 1)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_class_PsrComponents_Http_Ext_Quic_Connection_verdict, 0, 1, IS_VOID, 0)
	ZEND_ARG_TYPE_INFO(0, alert, IS_LONG, 1)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, message, IS_STRING, 0, "\'\'")
ZEND_END_ARG_INFO()

ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, __construct);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, connect);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, socket);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, nextTimer);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, process);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, established);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, answered);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, alpn);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, openBidirectional);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, availableBidirectional);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, openUnidirectional);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, write);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, writable);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, read);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, finished);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, incoming);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, resetReceived);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, resetFinalSize);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, stopReceived);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, reset);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, stop);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, keepAlive);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, close);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, closed);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, pendingCertificates);
ZEND_METHOD(PsrComponents_Http_Ext_Quic_Connection, verdict);

static const zend_function_entry class_PsrComponents_Http_Ext_Quic_Connection_methods[] = {
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, __construct, arginfo_class_PsrComponents_Http_Ext_Quic_Connection___construct, ZEND_ACC_PRIVATE)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, connect, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_connect, ZEND_ACC_PUBLIC|ZEND_ACC_STATIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, socket, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_socket, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, nextTimer, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_nextTimer, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, process, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_process, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, established, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_established, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, answered, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_answered, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, alpn, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_alpn, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, openBidirectional, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_openBidirectional, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, availableBidirectional, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_availableBidirectional, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, openUnidirectional, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_openUnidirectional, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, write, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_write, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, writable, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_writable, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, read, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_read, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, finished, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_finished, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, incoming, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_incoming, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, resetReceived, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_resetReceived, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, resetFinalSize, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_resetFinalSize, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, stopReceived, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_stopReceived, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, reset, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_reset, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, stop, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_stop, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, keepAlive, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_keepAlive, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, close, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_close, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, closed, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_closed, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, pendingCertificates, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_pendingCertificates, ZEND_ACC_PUBLIC)
	ZEND_ME(PsrComponents_Http_Ext_Quic_Connection, verdict, arginfo_class_PsrComponents_Http_Ext_Quic_Connection_verdict, ZEND_ACC_PUBLIC)
	ZEND_FE_END
};

static void register_psr_http_symbols(int module_number)
{
	REGISTER_LONG_CONSTANT("PsrComponents\\Http\\Ext\\Quic\\API_VERSION", 2, CONST_PERSISTENT);
}

static zend_class_entry *register_class_PsrComponents_Http_Ext_Quic_Connection(void)
{
	zend_class_entry ce, *class_entry;

	INIT_NS_CLASS_ENTRY(ce, "PsrComponents\\Http\\Ext\\Quic", "Connection", class_PsrComponents_Http_Ext_Quic_Connection_methods);
	class_entry = zend_register_internal_class_with_flags(&ce, NULL, ZEND_ACC_FINAL|ZEND_ACC_NOT_SERIALIZABLE);

	return class_entry;
}

static zend_class_entry *register_class_PsrComponents_Http_Ext_Quic_Exception(zend_class_entry *class_entry_RuntimeException)
{
	zend_class_entry ce, *class_entry;

	INIT_NS_CLASS_ENTRY(ce, "PsrComponents\\Http\\Ext\\Quic", "Exception", NULL);
	class_entry = zend_register_internal_class_with_flags(&ce, class_entry_RuntimeException, ZEND_ACC_FINAL);

	zval const_RESOLVE_value;
	ZVAL_LONG(&const_RESOLVE_value, 1);
	zend_string *const_RESOLVE_name = zend_string_init_interned("RESOLVE", sizeof("RESOLVE") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_RESOLVE_name, &const_RESOLVE_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_RESOLVE_name);

	zval const_CONNECT_value;
	ZVAL_LONG(&const_CONNECT_value, 2);
	zend_string *const_CONNECT_name = zend_string_init_interned("CONNECT", sizeof("CONNECT") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_CONNECT_name, &const_CONNECT_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_CONNECT_name);

	zval const_REFUSED_value;
	ZVAL_LONG(&const_REFUSED_value, 3);
	zend_string *const_REFUSED_name = zend_string_init_interned("REFUSED", sizeof("REFUSED") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_REFUSED_name, &const_REFUSED_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_REFUSED_name);

	zval const_UNREACHABLE_value;
	ZVAL_LONG(&const_UNREACHABLE_value, 4);
	zend_string *const_UNREACHABLE_name = zend_string_init_interned("UNREACHABLE", sizeof("UNREACHABLE") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_UNREACHABLE_name, &const_UNREACHABLE_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_UNREACHABLE_name);

	zval const_VERSION_NEGOTIATION_value;
	ZVAL_LONG(&const_VERSION_NEGOTIATION_value, 5);
	zend_string *const_VERSION_NEGOTIATION_name = zend_string_init_interned("VERSION_NEGOTIATION", sizeof("VERSION_NEGOTIATION") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_VERSION_NEGOTIATION_name, &const_VERSION_NEGOTIATION_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_VERSION_NEGOTIATION_name);

	zval const_HANDSHAKE_value;
	ZVAL_LONG(&const_HANDSHAKE_value, 6);
	zend_string *const_HANDSHAKE_name = zend_string_init_interned("HANDSHAKE", sizeof("HANDSHAKE") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_HANDSHAKE_name, &const_HANDSHAKE_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_HANDSHAKE_name);

	zval const_PROTOCOL_value;
	ZVAL_LONG(&const_PROTOCOL_value, 7);
	zend_string *const_PROTOCOL_name = zend_string_init_interned("PROTOCOL", sizeof("PROTOCOL") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_PROTOCOL_name, &const_PROTOCOL_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_PROTOCOL_name);

	zval const_PEER_CLOSED_value;
	ZVAL_LONG(&const_PEER_CLOSED_value, 8);
	zend_string *const_PEER_CLOSED_name = zend_string_init_interned("PEER_CLOSED", sizeof("PEER_CLOSED") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_PEER_CLOSED_name, &const_PEER_CLOSED_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_PEER_CLOSED_name);

	zval const_CLOSED_value;
	ZVAL_LONG(&const_CLOSED_value, 9);
	zend_string *const_CLOSED_name = zend_string_init_interned("CLOSED", sizeof("CLOSED") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_CLOSED_name, &const_CLOSED_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_CLOSED_name);

	zval const_IDLE_value;
	ZVAL_LONG(&const_IDLE_value, 10);
	zend_string *const_IDLE_name = zend_string_init_interned("IDLE", sizeof("IDLE") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_IDLE_name, &const_IDLE_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_IDLE_name);

	zval const_STATELESS_RESET_value;
	ZVAL_LONG(&const_STATELESS_RESET_value, 11);
	zend_string *const_STATELESS_RESET_name = zend_string_init_interned("STATELESS_RESET", sizeof("STATELESS_RESET") - 1, 1);
	zend_declare_typed_class_constant(class_entry, const_STATELESS_RESET_name, &const_STATELESS_RESET_value, ZEND_ACC_PUBLIC, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(const_STATELESS_RESET_name);

	zval property_event_default_value;
	ZVAL_UNDEF(&property_event_default_value);
	zend_string *property_event_name = zend_string_init("event", sizeof("event") - 1, 1);
	zend_declare_typed_property(class_entry, property_event_name, &property_event_default_value, ZEND_ACC_PUBLIC|ZEND_ACC_READONLY, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG));
	zend_string_release(property_event_name);

	zval property_error_default_value;
	ZVAL_UNDEF(&property_error_default_value);
	zend_string *property_error_name = zend_string_init("error", sizeof("error") - 1, 1);
	zend_declare_typed_property(class_entry, property_error_name, &property_error_default_value, ZEND_ACC_PUBLIC|ZEND_ACC_READONLY, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG|MAY_BE_NULL));
	zend_string_release(property_error_name);

	zval property_application_default_value;
	ZVAL_UNDEF(&property_application_default_value);
	zend_string *property_application_name = zend_string_init("application", sizeof("application") - 1, 1);
	zend_declare_typed_property(class_entry, property_application_name, &property_application_default_value, ZEND_ACC_PUBLIC|ZEND_ACC_READONLY, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_BOOL));
	zend_string_release(property_application_name);

	zval property_reason_default_value;
	ZVAL_UNDEF(&property_reason_default_value);
	zend_string *property_reason_name = zend_string_init("reason", sizeof("reason") - 1, 1);
	zend_declare_typed_property(class_entry, property_reason_name, &property_reason_default_value, ZEND_ACC_PUBLIC|ZEND_ACC_READONLY, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_STRING));
	zend_string_release(property_reason_name);

	zval property_alert_default_value;
	ZVAL_UNDEF(&property_alert_default_value);
	zend_string *property_alert_name = zend_string_init("alert", sizeof("alert") - 1, 1);
	zend_declare_typed_property(class_entry, property_alert_name, &property_alert_default_value, ZEND_ACC_PUBLIC|ZEND_ACC_READONLY, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG|MAY_BE_NULL));
	zend_string_release(property_alert_name);

	zval property_nanoseconds_default_value;
	ZVAL_UNDEF(&property_nanoseconds_default_value);
	zend_string *property_nanoseconds_name = zend_string_init("nanoseconds", sizeof("nanoseconds") - 1, 1);
	zend_declare_typed_property(class_entry, property_nanoseconds_name, &property_nanoseconds_default_value, ZEND_ACC_PUBLIC|ZEND_ACC_READONLY, NULL, (zend_type) ZEND_TYPE_INIT_MASK(MAY_BE_LONG|MAY_BE_NULL));
	zend_string_release(property_nanoseconds_name);

	return class_entry;
}
