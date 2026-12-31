<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A small Pusher-protocol WebSocket client for the Reverb tests (P5-N2): text frames under 64 KB only, which is all the
 * mobile channel uses.
 */
final class TabletSocket
{
    private const int TIMEOUT_SECONDS = 5;

    public private(set) string $socketId;

    /**
     * @param  resource  $stream
     */
    private function __construct(private $stream) {}

    /**
     * Wait until Reverb answers its health check.
     */
    public static function waitForServer(int $port, Process $server): void
    {
        $deadline = microtime(true) + 20;

        while (microtime(true) < $deadline && $server->isRunning()) {
            if (@file_get_contents("http://127.0.0.1:{$port}/up", false, stream_context_create(['http' => ['timeout' => 1]])) !== false) {
                return;
            }

            usleep(100_000);
        }

        throw new RuntimeException('Reverb did not start: '.$server->getOutput().$server->getErrorOutput());
    }

    public static function connect(int $port, string $key): self
    {
        $stream = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $error, self::TIMEOUT_SECONDS)
            ?: throw new RuntimeException("No connection to Reverb: {$error}");
        stream_set_timeout($stream, self::TIMEOUT_SECONDS);
        fwrite($stream, implode("\r\n", [
            "GET /app/{$key}?protocol=7 HTTP/1.1", "Host: 127.0.0.1:{$port}", 'Upgrade: websocket', 'Connection: Upgrade',
            'Sec-WebSocket-Key: '.base64_encode(random_bytes(16)), 'Sec-WebSocket-Version: 13', '', '',
        ]));

        if (! str_contains((string) fgets($stream), ' 101 ')) {
            throw new RuntimeException('Reverb refused the WebSocket handshake.');
        }

        while (trim((string) fgets($stream)) !== '') {
            // The rest of the handshake headers.
        }

        $tablet = new self($stream);
        $tablet->socketId = $tablet->receive()['data']['socket_id'];

        return $tablet;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function send(string $event, array $data, ?string $channel = null): void
    {
        $payload = json_encode(array_filter(['event' => $event, 'data' => (object) $data, 'channel' => $channel]), JSON_THROW_ON_ERROR);
        $length = strlen($payload);
        $mask = random_bytes(4);
        // A client frame is always masked (RFC 6455 §5.3).
        $header = chr(0x81).($length < 126 ? chr(0x80 | $length) : chr(0x80 | 126).pack('n', $length));

        fwrite($this->stream, $header.$mask.($payload ^ str_pad('', $length, $mask)));
    }

    /**
     * The next message, with its `data` decoded.
     *
     * @return array<string, mixed>
     */
    public function receive(): array
    {
        $length = ord($this->read(2)[1]) & 0x7F;

        if ($length === 126) {
            $length = unpack('n', $this->read(2))[1];
        }

        $message = json_decode($this->read($length), true, flags: JSON_THROW_ON_ERROR);

        if (is_string($message['data'] ?? null)) {
            $message['data'] = json_decode($message['data'], true, flags: JSON_THROW_ON_ERROR);
        }

        return $message;
    }

    private function read(int $length): string
    {
        $bytes = '';

        while (strlen($bytes) < $length) {
            $part = fread($this->stream, $length - strlen($bytes));

            if ($part === false || $part === '') {
                throw new RuntimeException('Reverb sent nothing within '.self::TIMEOUT_SECONDS.' seconds.');
            }

            $bytes .= $part;
        }

        return $bytes;
    }
}
