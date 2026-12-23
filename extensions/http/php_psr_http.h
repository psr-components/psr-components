#ifndef PHP_PSR_HTTP_H
#define PHP_PSR_HTTP_H

extern zend_module_entry psr_http_module_entry;
#define phpext_psr_http_ptr &psr_http_module_entry

#define PHP_PSR_HTTP_VERSION "0.11.x-dev"

ZEND_BEGIN_MODULE_GLOBALS(psr_http)
    unsigned char *arena;
ZEND_END_MODULE_GLOBALS(psr_http)

ZEND_EXTERN_MODULE_GLOBALS(psr_http)

#define PSR_HTTP_G(v) ZEND_MODULE_GLOBALS_ACCESSOR(psr_http, v)

#if defined(ZTS) && defined(COMPILE_DL_PSR_HTTP)
ZEND_TSRMLS_CACHE_EXTERN()
#endif

#endif
