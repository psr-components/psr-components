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

void psr_http_quic_throw(const psr_http_quic_failure *failure)
{
    zval exception;
    zend_string *reason = failure->reason != NULL ? failure->reason : ZSTR_EMPTY_ALLOC();

    object_init_ex(&exception, psr_http_quic_exception_ce);
    zend_object *object = Z_OBJ(exception);

    zend_update_property_str(zend_ce_exception, object, ZEND_STRL("message"), reason);
    zend_update_property_long(psr_http_quic_exception_ce, object, ZEND_STRL("event"), failure->event);
    psr_http_quic_set_long_or_null(object, ZEND_STRL("error"), failure->error, failure->has_error);
    zend_update_property_bool(psr_http_quic_exception_ce, object, ZEND_STRL("application"), failure->application);
    zend_update_property_str(psr_http_quic_exception_ce, object, ZEND_STRL("reason"), reason);
    psr_http_quic_set_long_or_null(object, ZEND_STRL("alert"), failure->alert, failure->has_alert);
    psr_http_quic_set_long_or_null(object, ZEND_STRL("nanoseconds"), failure->nanoseconds, failure->has_nanoseconds);

    zend_throw_exception_object(&exception);
}
