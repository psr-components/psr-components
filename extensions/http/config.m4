PHP_ARG_ENABLE([psr-http],
  [whether to enable the psr_http extension],
  [AS_HELP_STRING([--enable-psr-http],
    [Enable the psr_http extension])],
  [no])

PHP_ARG_ENABLE([psr-http-interop],
  [whether to build psr_http for the QUIC Interop Runner],
  [AS_HELP_STRING([--enable-psr-http-interop],
    [Build psr_http with what the QUIC Interop Runner needs, such as the TLS key log])],
  [no],
  [no])

if test "$PHP_PSR_HTTP" != "no"; then
  AC_MSG_CHECKING([whether pointers are 64 bits wide])
  AC_COMPUTE_INT([PSR_HTTP_POINTER_SIZE], [sizeof(void *)], [], [PSR_HTTP_POINTER_SIZE=0])
  if test "$PSR_HTTP_POINTER_SIZE" != "8"; then
    AC_MSG_RESULT([no])
    AC_MSG_ERROR([psr_http needs a 64-bit build of PHP, where int and pointers are 64 bits wide; this target's pointers are $PSR_HTTP_POINTER_SIZE bytes. Use the PHP transport that psr-components/http-client ships on this platform.])
  fi
  AC_MSG_RESULT([yes])

  PKG_CHECK_MODULES([OPENSSL], [openssl >= 3.5.0], [], [
    AC_MSG_ERROR([psr_http needs OpenSSL 3.5 or newer, found through pkg-config. Install it, or set PKG_CONFIG_PATH to the directory that holds its openssl.pc.])
  ])
  PHP_EVAL_INCLINE([$OPENSSL_CFLAGS])
  PHP_EVAL_LIBLINE([$OPENSSL_LIBS], [PSR_HTTP_SHARED_LIBADD])

  if test "$PHP_PSR_HTTP_INTEROP" != "no"; then
    AC_DEFINE([PSR_HTTP_INTEROP], [1], [Define to 1 to build psr_http for the QUIC Interop Runner.])
  fi

  AC_CHECK_HEADERS([arpa/inet.h netinet/in.h netinet/ip.h unistd.h sys/endian.h endian.h byteswap.h])
  AC_CHECK_FUNCS([explicit_bzero memset_s recvmmsg sendmmsg])
  AC_CHECK_DECLS([be64toh], [], [], [[
#ifdef HAVE_ENDIAN_H
#  include <endian.h>
#endif
#ifdef HAVE_SYS_ENDIAN_H
#  include <sys/endian.h>
#endif
]])
  AC_CHECK_DECLS([bswap_64], [], [], [[
#include <byteswap.h>
]])
  AC_C_BIGENDIAN

  PSR_HTTP_SOURCES="psr_http.c quic/connection.c quic/exception.c quic/socket.c quic/streams.c quic/tls.c"
  for source in $(cat "$srcdir/vendor/ngtcp2/SOURCES"); do
    PSR_HTTP_SOURCES="$PSR_HTTP_SOURCES $source"
  done

  PHP_NEW_EXTENSION([psr_http], [$PSR_HTTP_SOURCES], [$ext_shared], [],
    [-DNGTCP2_STATICLIB -DHAVE_CONFIG_H -fvisibility=hidden])
  PHP_ADD_BUILD_DIR([$ext_builddir/quic $ext_builddir/vendor/ngtcp2/lib $ext_builddir/vendor/ngtcp2/crypto $ext_builddir/vendor/ngtcp2/crypto/ossl])
  PHP_ADD_INCLUDE([$ext_srcdir/vendor/ngtcp2/lib/includes])
  PHP_ADD_INCLUDE([$ext_srcdir/vendor/ngtcp2/lib])
  PHP_ADD_INCLUDE([$ext_srcdir/vendor/ngtcp2/crypto/includes])
  PHP_ADD_INCLUDE([$ext_srcdir/vendor/ngtcp2/crypto])
  PHP_SUBST([PSR_HTTP_SHARED_LIBADD])
fi
