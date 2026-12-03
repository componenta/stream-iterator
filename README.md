# Componenta Stream Iterator

Iterator for reading PSR-7 streams in chunks of up to the configured size.

Use it for uploads, downloads, hashing, conversion, and other streaming workflows where loading the full body into memory is unnecessary.

## Installation

```bash
composer require componenta/stream-iterator
```

Requires `psr/http-message`.

## Related Packages

| Package | Why it matters here |
|---|---|
| `psr/http-message` | `StreamIterator` reads PSR-7 `StreamInterface`. |
| `componenta/iterator` | Use it when replayable iteration is needed; stream iteration keeps only the current chunk. |
| `componenta/image-converter` | Upload streams can be read before media processing. |

## Usage

```php
use Componenta\Stdlib\StreamIterator;

$iterator = new StreamIterator($stream, bytesPerIteration: 1024);

foreach ($iterator as $offset => $chunk) {
    // $offset is the stream position where the chunk started.
}
```

## Contract

`StreamIterator` implements `Iterator` and `Stringable`.

Important behavior:

- `current()` is idempotent
- reading happens during `rewind()` and `next()`
- repeated calls to `current()` do not consume more bytes
- `key()` returns the chunk start offset; a negative position is rejected before reading data
- `withStream()` returns an iterator with a replacement stream and an empty current chunk
- `withBytes()` copies the current chunk and shares the original stream cursor
- short reads are yielded separately, without joining them into larger blocks
- an empty read before EOF throws `RuntimeException` by default, preventing indefinite iteration
- explicitly pass `allowEmptyReads: true` to permit an empty chunk at the current offset for manual readiness-driven use; a later chunk can have the same offset
- a read larger than requested throws `RuntimeException`
- a failed rewind or advance invalidates the current chunk and clears its data

`foreach` starts with `rewind()` and requires a rewindable stream that reports its byte position accurately as a nonnegative PHP integer. On narrow PHP builds, offsets outside the integer range cannot be represented; a wrapped positive offset cannot be distinguished from an actual small offset by this API alone. Call `next()` to start at the stream's current position. For non-blocking streams, opt into `allowEmptyReads: true` and use manual steps around the stream's readiness notifications. Do not use an unrestricted `foreach` or `iterator_to_array()` with this policy: an idle stream can yield indefinitely. A loop collecting results by byte offset can overwrite an empty chunk when bytes later arrive at that offset.

The caller owns the stream lifecycle. String conversion delegates to the stream and can move its cursor while the iterator retains its current chunk.

## Memory Model

The iterator keeps only the current chunk. It does not cache previous chunks and does not make a one-shot stream replayable. Use `componenta/iterator` if you need replayable iteration.
