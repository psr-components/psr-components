#ifdef HAVE_CONFIG_H
#  include <config.h>
#endif

#include "php.h"
#include "zend_exceptions.h"

#include "quic.h"

zend_class_entry *psr_http_quic_exception_ce;

static void psr_http_quic_set_long_or_null(zend_object *exception, const char *name, size_t name_length, zend_long value, bool has_value)
{
    if (has_value) {
        zend_update_property_long(psr_http_quic_exception_ce, exception, name, name_length, value);
    } else {
        zend_update_property_null(psr_http_quic_exception_ce, exception, name, name_length);
    }
}

void psr_http_quic_throw(int event, zend_long error, bool has_error, bool application, const char *reason, zend_long alert, bool has_alert, zend_long nanoseconds, bool has_nanoseconds)
{
    zval exception;

    object_init_ex(&exception, psr_http_quic_exception_ce);
    zend_object *object = Z_OBJ(exception);

    zend_update_property_string(zend_ce_exception, object, ZEND_STRL("message"), reason);
    zend_update_property_long(psr_http_quic_exception_ce, object, ZEND_STRL("event"), event);
    psr_http_quic_set_long_or_null(object, ZEND_STRL("error"), error, has_error);
    zend_update_property_bool(psr_http_quic_exception_ce, object, ZEND_STRL("application"), application);
    zend_update_property_string(psr_http_quic_exception_ce, object, ZEND_STRL("reason"), reason);
    psr_http_quic_set_long_or_null(object, ZEND_STRL("alert"), alert, has_alert);
    psr_http_quic_set_long_or_null(object, ZEND_STRL("nanoseconds"), nanoseconds, has_nanoseconds);

    zend_throw_exception_object(&exception);
}
