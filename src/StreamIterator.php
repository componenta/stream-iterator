<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Iterator for reading a PSR-7 stream in chunks.
 *
 * @implements \Iterator<int, string>
 */
final class StreamIterator implements \Iterator, \Stringable
{
    private(set) int $bytesPerIteration;
    private StreamInterface $stream;
    private ?string $current = null;
    private int $key = 0;
    private bool $valid = false;

    /**
     * @param StreamInterface $stream The stream to iterate over.
     * @param int $bytesPerIteration Number of bytes to read per iteration.
     * @param bool $allowEmptyReads Opt into manual readiness-driven iteration on nonblocking streams.
     * @throws RuntimeException If the stream is not readable.
     */
    public function __construct(
        StreamInterface $stream,
        int $bytesPerIteration = 1024,
        private readonly bool $allowEmptyReads = false,
    ) {
        $this->assertReadable($stream);
        $this->assertPositiveBytes($bytesPerIteration);

        $this->stream            = $stream;
        $this->bytesPerIteration = $bytesPerIteration;
    }

    /**
     * Converts the borrowed stream to a string using its native cursor behavior.
     */
    public function __toString(): string
    {
        return (string) $this->stream;
    }

    /**
     * Creates a new instance with a different stream.
     *
     * @param StreamInterface $stream The new stream.
     * @return self
     */
    public function withStream(StreamInterface $stream): self
    {
        $this->assertReadable($stream);

        $copy = clone $this;
        $copy->stream = $stream;
        $copy->current = null;
        $copy->key = 0;
        $copy->valid = false;

        return $copy;
    }

    /**
     * Creates a new instance with different bytes per iteration.
     *
     * @param int $bytes Number of bytes.
     * @return self
     */
    public function withBytes(int $bytes): self
    {
        $this->assertPositiveBytes($bytes);

        $copy = clone $this;
        $copy->bytesPerIteration = $bytes;

        return $copy;
    }

    /**
     * Returns the current chunk without reading the stream.
     */
    public function current(): string
    {
        return $this->current ?? '';
    }

    /**
     * Advances to the next chunk.
     */
    public function next(): void
    {
        $this->readNextChunk();
    }

    /**
     * Returns the current position in the stream.
     */
    public function key(): int
    {
        return $this->key;
    }

    /**
     * Checks whether a current chunk is available.
     */
    public function valid(): bool
    {
        return $this->valid;
    }

    /**
     * Rewinds the stream to the beginning.
     */
    public function rewind(): void
    {
        $this->current = null;
        $this->valid = false;
        $this->stream->rewind();
        $this->readNextChunk();
    }

    private function readNextChunk(): void
    {
        // Never expose the previous chunk as valid after a failed advance.
        $this->current = null;
        $this->valid = false;

        if ($this->stream->eof()) {
            return;
        }

        $position = $this->stream->tell();
        if ($position < 0) {
            throw new RuntimeException('Stream returned a negative position.');
        }
        $this->key = $position;
        $chunk = $this->stream->read($this->bytesPerIteration);
        if ($chunk === '') {
            if ($this->stream->eof()) {
                return;
            }
            if (!$this->allowEmptyReads) {
                throw new RuntimeException('Stream read made no progress before EOF.');
            }
        }
        if (strlen($chunk) > $this->bytesPerIteration) {
            throw new RuntimeException('Stream returned more bytes than requested.');
        }

        $this->current = $chunk;
        $this->valid   = true;
    }

    private function assertReadable(StreamInterface $stream): void
    {
        if (!$stream->isReadable()) {
            throw new RuntimeException('Stream is not readable');
        }
    }

    private function assertPositiveBytes(int $bytes): void
    {
        if ($bytes < 1) {
            throw new RuntimeException('Bytes per iteration must be greater than zero');
        }
    }
}
