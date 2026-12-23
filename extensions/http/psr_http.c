#ifdef HAVE_CONFIG_H
#  include <config.h>
#endif

#include "php.h"
#include "ext/standard/info.h"
#include "ext/spl/spl_exceptions.h"

#include <openssl/crypto.h>
#include <ngtcp2/ngtcp2.h>
#include <ngtcp2/ngtcp2_crypto_ossl.h>

#include "php_psr_http.h"
#include "quic/quic.h"
#include "psr_http_arginfo.h"

ZEND_DECLARE_MODULE_GLOBALS(psr_http)

static PHP_GINIT_FUNCTION(psr_http)
{
#if defined(ZTS) && defined(COMPILE_DL_PSR_HTTP)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    psr_http_globals->arena = NULL;
}

static PHP_GSHUTDOWN_FUNCTION(psr_http)
{
    if (psr_http_globals->arena != NULL) {
        pefree(psr_http_globals->arena, true);
        psr_http_globals->arena = NULL;
    }
}

PHP_MINIT_FUNCTION(psr_http)
{
    if (OpenSSL_version_num() < 0x30500000L) {
        zend_error(E_CORE_WARNING, "psr_http needs OpenSSL 3.5 or newer at run time and found %s; upgrade OpenSSL or remove the extension.", OpenSSL_version(OPENSSL_VERSION));
        return FAILURE;
    }

    if (ngtcp2_crypto_ossl_init() != 0) {
        ngtcp2_crypto_ossl_free();
        zend_error(E_CORE_WARNING, "psr_http could not start because OpenSSL %s could not provide an algorithm QUIC needs; check the OpenSSL provider configuration or remove the extension.", OpenSSL_version(OPENSSL_VERSION));
        return FAILURE;
    }

    register_psr_http_symbols(module_number);

    psr_http_quic_connection_ce = register_class_PsrComponents_Http_Ext_Quic_Connection();
    psr_http_quic_connection_init(psr_http_quic_connection_ce);
    psr_http_quic_exception_ce = register_class_PsrComponents_Http_Ext_Quic_Exception(spl_ce_RuntimeException);

    return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(psr_http)
{
    ngtcp2_crypto_ossl_free();

    return SUCCESS;
}

PHP_MINFO_FUNCTION(psr_http)
{
    zend_string *name = zend_string_init(ZEND_STRL("PsrComponents\\Http\\Ext\\Quic\\API_VERSION"), false);
    zval *api_version = zend_get_constant_ex(name, NULL, ZEND_FETCH_CLASS_SILENT);
    zend_string_release(name);
    char api[MAX_LENGTH_OF_LONG];
    snprintf(api, sizeof(api), ZEND_LONG_FMT, api_version != NULL ? zval_get_long(api_version) : 0);

    php_info_print_table_start();
    php_info_print_table_row(2, "version", PHP_PSR_HTTP_VERSION);
    php_info_print_table_row(2, "ngtcp2", ngtcp2_version(0)->version_str);
    php_info_print_table_row(2, "OpenSSL", OpenSSL_version(OPENSSL_VERSION));
    php_info_print_table_row(2, "QUIC API version", api);
#ifdef PSR_HTTP_INTEROP
    php_info_print_table_row(2, "interop build", "yes");
#else
    php_info_print_table_row(2, "interop build", "no");
#endif
    php_info_print_table_end();
}

zend_module_entry psr_http_module_entry = {
    STANDARD_MODULE_HEADER,
    "psr_http",
    NULL,
    PHP_MINIT(psr_http),
    PHP_MSHUTDOWN(psr_http),
    NULL,
    NULL,
    PHP_MINFO(psr_http),
    PHP_PSR_HTTP_VERSION,
    PHP_MODULE_GLOBALS(psr_http),
    PHP_GINIT(psr_http),
    PHP_GSHUTDOWN(psr_http),
    NULL,
    STANDARD_MODULE_PROPERTIES_EX
};

#ifdef COMPILE_DL_PSR_HTTP
#ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
#endif
ZEND_GET_MODULE(psr_http)
#endif
