#ifndef PSR_HTTP_QUIC_H
#define PSR_HTTP_QUIC_H

#include "php.h"

extern zend_class_entry *psr_http_quic_connection_ce;
extern zend_class_entry *psr_http_quic_exception_ce;

void psr_http_quic_connection_init(zend_class_entry *ce);

void psr_http_quic_throw(int event, zend_long error, bool has_error, bool application, const char *reason, zend_long alert, bool has_alert, zend_long nanoseconds, bool has_nanoseconds);

#endif
