<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Tls13;

final class Rfc8448
{
    public const string SHARED_SECRET = '8bd4054fb55b9d63fdfbacf9f04b9f0d35e6d63f537563efd46272900f89492d';
    public const string HELLO_HASH = '860c06edc07858ee8e78f0e7428c58edd6b43f2ca3e6e95f02ed063cf0e1cad8';
    public const string CLIENT_HANDSHAKE_TRAFFIC_SECRET = 'b3eddb126e067f35a780b3abf45e2d8f3b1a950738f52e9600746a0e27a55a21';
    public const string SERVER_HANDSHAKE_TRAFFIC_SECRET = 'b67b7d690cc16c4e75e54213cb2d37b4e9c912bcded9105d42befd59d391ad38';
    public const string CERTIFICATE_VERIFY_HASH = 'edb7725fa7a3473b031ec8ef65a2485493900138a2b91291407d7951a06110ed';
    public const string SERVER_FINISHED_HASH = '9608102a0f1ccc6db6250b7b7e417b1a000eaada3daae4777a7686c9ff83df13';
    public const string CLIENT_APPLICATION_TRAFFIC_SECRET = '9e40646ce79a7f9dc05af8889bce6552875afa0b06df0087f792ebb7c17504a5';
    public const string SERVER_APPLICATION_TRAFFIC_SECRET = 'a11af9f05531f856ad47116b45a950328204b4f44bfb6b3a4b4f1f3fcb631643';
    public const string SERVER_VERIFY_DATA = '9b9b141d906337fbd2cbdce71df4deda4ab42c309572cb7fffee5454b78f0718';
    public const string CLIENT_VERIFY_DATA = 'a8ec436d677634ae525ac1fcebe11a039ec17694fac6e98527b642f2edd5ce61';
}
