<?php

declare(strict_types=1);

$socket = stream_socket_server('udp://127.0.0.1:0', $errorCode, $errorMessage, STREAM_SERVER_BIND);

if ($socket === false) {
    fwrite(STDERR, "Cannot bind: {$errorMessage}" . PHP_EOL);
    exit(1);
}

$name = stream_socket_get_name($socket, false);
echo $name === false ? '0' : substr((string) strrchr($name, ':'), 1), PHP_EOL;
fflush(STDOUT);

$answers = [
    1 => ["\xc0\x00\x02\x01", "\xc0\x00\x02\x02"],
    28 => ["\x20\x01\x0d\xb8" . str_repeat("\x00", 11) . "\x01"],
    16 => array_fill(0, 20, "\x28" . str_repeat('abcdefghij', 4)),
];

$answer = static function (string $query) use ($answers): ?string {
    $length = \strlen($query);
    $offset = 12;

    while ($offset < $length && ($label = \ord($query[$offset])) !== 0) {
        if ($label > 63) {
            return null;
        }

        $offset += $label + 1;
    }

    if ($offset + 5 > $length) {
        return null;
    }

    $type = \ord($query[$offset + 1]) << 8 | \ord($query[$offset + 2]);
    $records = '';
    $count = 0;

    foreach ($answers[$type] ?? [] as $data) {
        $records .= "\xc0\x0c" . pack('nnNn', $type, 1, 300, \strlen($data)) . $data;
        ++$count;
    }

    return substr($query, 0, 2) . pack('nnnnn', 0x8180, 1, $count, 0, 0) . substr($query, 12, $offset + 5 - 12) . $records;
};

$send = static function (string $reply, mixed $peer) use ($socket): void {
    if (\is_string($peer)) {
        stream_socket_sendto($socket, $reply, 0, $peer);
    }
};

while (true) {
    $query = stream_socket_recvfrom($socket, 65535, 0, $peer);

    if ($query === false) {
        exit(1);
    }

    $reply = $answer($query);

    if ($reply !== null) {
        $send($reply, $peer);
    }
}
