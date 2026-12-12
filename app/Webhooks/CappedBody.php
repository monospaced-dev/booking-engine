<?php

namespace App\Webhooks;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Where a receiver's reply body is written. Once it holds more than its cap it
 * accepts nothing more, which makes curl abort the transfer, so a receiver
 * can't make the worker download (and hold in memory) a huge reply.
 */
class CappedBody implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    public function __construct(private int $maxBytes)
    {
        $this->stream = Utils::streamFor(fopen('php://temp', 'r+'));
    }

    public function write($string): int
    {
        if ($this->stream->getSize() + strlen($string) > $this->maxBytes) {
            return 0; // curl treats a short write as an error and stops
        }

        return $this->stream->write($string);
    }
}
