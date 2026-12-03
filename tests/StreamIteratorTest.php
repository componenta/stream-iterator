<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests;

use Componenta\Stdlib\StreamIterator;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

it('iterates stream chunks without consuming data on repeated current calls', function (): void {
    $iterator = new StreamIterator(Stream::create('abcdef'), 2);

    $iterator->rewind();

    expect($iterator->current())->toBe('ab')
        ->and($iterator->current())->toBe('ab');

    $iterator->next();

    expect($iterator->current())->toBe('cd');
});

it('yields every chunk exactly once during foreach iteration', function (): void {
    $iterator = new StreamIterator(Stream::create('abcdef'), 2);

    expect(iterator_to_array($iterator, preserve_keys: false))
        ->toBe(['ab', 'cd', 'ef']);
});

it('leaves the borrowed stream open at the first chunk when traversal stops early', function (): void {
    $stream = Stream::create("a\0bc");
    $iterator = new StreamIterator($stream, 2);

    foreach ($iterator as $chunk) {
        expect($chunk)->toBe("a\0");
        break;
    }
    unset($iterator);

    expect($stream->tell())->toBe(2)
        ->and($stream->read(2))->toBe('bc');
});

it('rejects non-positive chunk sizes', function (): void {
    $stream = Stream::create('abc');
    $iterator = new StreamIterator($stream);

    expect(fn () => new StreamIterator($stream, 0))->toThrow(RuntimeException::class)
        ->and(fn () => $iterator->withBytes(-1))->toThrow(RuntimeException::class)
        ->and($iterator->bytesPerIteration)->toBe(1024);
});

it('rejects an unreadable stream on construction and replacement', function (): void {
    $closed = Stream::create('abc');
    $closed->close();
    $iterator = new StreamIterator(Stream::create('abc'));

    expect(fn () => new StreamIterator($closed))->toThrow(RuntimeException::class, 'Stream is not readable')
        ->and(fn () => $iterator->withStream($closed))->toThrow(RuntimeException::class, 'Stream is not readable');
});

it('allows a temporarily empty chunk and can advance when bytes become available', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('eof')->willReturn(false);
    $stream->method('tell')->willReturnOnConsecutiveCalls(0, 2, 2);
    $stream->expects($this->exactly(3))->method('read')->with(2)
        ->willReturnOnConsecutiveCalls('ab', '', 'cd');

    $iterator = new StreamIterator($stream, 2, allowEmptyReads: true);
    $iterator->rewind();
    expect($iterator->current())->toBe('ab')->and($iterator->valid())->toBeTrue();

    $iterator->next();
    expect($iterator->valid())->toBeTrue()
        ->and($iterator->current())->toBe('')
        ->and($iterator->key())->toBe(2);

    $iterator->next();
    expect($iterator->valid())->toBeTrue()
        ->and($iterator->current())->toBe('cd')
        ->and($iterator->key())->toBe(2);
});

it('rejects a stalled read by default and clears previously published state', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('eof')->willReturn(false);
    $stream->method('tell')->willReturnOnConsecutiveCalls(0, 2);
    $stream->expects($this->exactly(2))->method('read')->with(2)
        ->willReturnOnConsecutiveCalls('ab', '');

    $iterator = new StreamIterator($stream, 2);
    $iterator->rewind();
    expect($iterator->current())->toBe('ab')->and($iterator->valid())->toBeTrue();
    expect(fn () => $iterator->next())
        ->toThrow(RuntimeException::class, 'Stream read made no progress before EOF.');
    expect($iterator->valid())->toBeFalse()->and($iterator->current())->toBe('');
});

it('keeps the explicit readiness policy in reconfigured iterators', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('eof')->willReturn(false);
    $stream->method('tell')->willReturn(0);
    $stream->expects($this->exactly(2))->method('read')->with(4)->willReturn('');

    $iterator = new StreamIterator($stream, 2, allowEmptyReads: true);
    $copy = $iterator->withBytes(4);
    $replacement = $copy->withStream($stream);
    foreach ([$copy, $replacement] as $configured) {
        $configured->next();
        expect($configured->valid())->toBeTrue()->and($configured->current())->toBe('');
    }
});

it('preserves short-read chunk boundaries and offsets and handles EOF established by reading', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('eof')->willReturnOnConsecutiveCalls(false, false, false, true);
    $stream->method('tell')->willReturnOnConsecutiveCalls(0, 1, 3);
    $stream->expects($this->exactly(3))->method('read')->with(4)
        ->willReturnOnConsecutiveCalls('a', "b\0", '');

    $iterator = new StreamIterator($stream, 4);
    expect(iterator_to_array($iterator))->toBe([0 => 'a', 1 => "b\0"])
        ->and($iterator->valid())->toBeFalse()->and($iterator->current())->toBe('');
});

it('rejects oversized reads without publishing a chunk', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('eof')->willReturn(false);
    $stream->method('tell')->willReturn(0);
    $stream->expects($this->once())->method('read')->with(2)->willReturn('abc');

    $iterator = new StreamIterator($stream, 2);
    expect(fn () => $iterator->rewind())
        ->toThrow(RuntimeException::class, 'Stream returned more bytes than requested.');
    expect($iterator->valid())->toBeFalse()->and($iterator->current())->toBe('');
});

it('invalidates the current chunk when rewinding fails', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('eof')->willReturn(false);
    $stream->method('tell')->willReturn(0);
    $stream->expects($this->once())->method('read')->with(2)->willReturn('ab');
    $failure = new RuntimeException('Cannot rewind');
    $stream->expects($this->exactly(2))->method('rewind')
        ->willReturnCallback(static function () use ($failure): void {
            static $calls = 0;
            if (++$calls === 2) {
                throw $failure;
            }
        });

    $iterator = new StreamIterator($stream, 2);
    $iterator->rewind();
    expect($iterator->valid())->toBeTrue();
    expect(fn () => $iterator->rewind())->toThrow(RuntimeException::class, 'Cannot rewind');
    expect($iterator->valid())->toBeFalse()->and($iterator->current())->toBe('');
});

it('handles empty streams, exact boundaries and partial binary chunks across repeated traversal', function (string $content, array $expected): void {
    $stream = Stream::create($content);
    $iterator = new StreamIterator($stream, 2);
    expect(iterator_to_array($iterator))->toBe($expected)
        ->and($iterator->valid())->toBeFalse()
        ->and($iterator->current())->toBe('')
        ->and(iterator_to_array($iterator))->toBe($expected);
})->with([
    ['', []],
    ['0', [0 => '0']],
    ["\0\xff", [0 => "\0\xff"]],
    ["\0\xff0", [0 => "\0\xff", 2 => '0']],
    ['abcd', [0 => 'ab', 2 => 'cd']],
]);

it('preserves original stream exceptions and does not expose stale chunks', function (string $stage): void {
    $failure = new RuntimeException($stage);
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    foreach (['eof' => false, 'tell' => 0, 'read' => 'ab'] as $method => $initial) {
        if ($method === $stage) {
            $stream->expects($this->exactly(2))->method($method)->willReturnCallback(
                static function () use ($initial, $failure): mixed {
                    static $count = 0;
                    if (++$count === 2) {
                        throw $failure;
                    }
                    return $initial;
                },
            );
        } else {
            $stream->method($method)->willReturn($initial);
        }
    }

    $iterator = new StreamIterator($stream, 2);
    $iterator->rewind();
    expect($iterator->valid())->toBeTrue()->and($iterator->current())->toBe('ab');

    $observed = null;
    try {
        $iterator->next();
    } catch (RuntimeException $error) {
        $observed = $error;
    }
    expect($observed)->toBe($failure)
        ->and($iterator->valid())->toBeFalse()
        ->and($iterator->current())->toBe('');
})->with(['eof', 'tell', 'read']);

it('preserves clone configuration and resets traversal only when replacing the stream', function (): void {
    $original = new StreamIterator(Stream::create('abcdef'), 2);
    $original->rewind();
    $resized = $original->withBytes(3);
    $replaced = $original->withStream(Stream::create('xyz'));

    expect($original->bytesPerIteration)->toBe(2)
        ->and($resized->bytesPerIteration)->toBe(3)
        ->and($resized->current())->toBe('ab')
        ->and($resized->key())->toBe(0)
        ->and($replaced->valid())->toBeFalse()
        ->and($replaced->current())->toBe('')
        ->and(iterator_to_array($replaced))->toBe([0 => 'xy', 2 => 'z']);

    // Resizing shares the underlying cursor, not the cached chunk state.
    $resized->next();
    expect($resized->current())->toBe('cde')
        ->and($resized->key())->toBe(2)
        ->and($original->current())->toBe('ab');
    $original->next();
    expect($original->current())->toBe('f')->and($original->key())->toBe(5);
});

it('delegates string conversion to the borrowed stream and retains the current chunk', function (): void {
    $stream = Stream::create('abcd');
    $iterator = new StreamIterator($stream, 2);
    $iterator->rewind();

    expect((string) $iterator)->toBe('abcd')
        ->and($stream->tell())->toBe(4)
        ->and($iterator->current())->toBe('ab')
        ->and($iterator->key())->toBe(0)
        ->and($iterator->valid())->toBeTrue();

    $iterator->next();
    expect($iterator->valid())->toBeFalse()->and($iterator->current())->toBe('');
});


it('rejects negative chunk offsets before reading and invalidates the previously published chunk', function (int $offset): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->exactly(2))->method('tell')->willReturnOnConsecutiveCalls(0, $offset);
    $stream->expects($this->once())->method('read')->with(2)->willReturn('ab');
    $iterator = new StreamIterator($stream, 2);
    $iterator->rewind();
    expect($iterator->valid())->toBeTrue();
    expect($iterator->current())->toBe('ab');
    expect(fn () => $iterator->next())
        ->toThrow(RuntimeException::class, 'Stream returned a negative position.');
    expect($iterator->valid())->toBeFalse();
    expect($iterator->current())->toBe('');
    expect($iterator->key())->toBe(0);
})->with([-1, PHP_INT_MIN]);

it('accepts a representable maximum chunk offset without overflowing integer arithmetic', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('eof')->willReturnOnConsecutiveCalls(false, true);
    $stream->expects($this->once())->method('tell')->willReturn(PHP_INT_MAX);
    $stream->expects($this->once())->method('read')->with(1)->willReturn('x');
    $iterator = new StreamIterator($stream, 1);
    $iterator->next();
    expect($iterator->key())->toBe(PHP_INT_MAX);
    expect($iterator->current())->toBe('x');
    expect($iterator->valid())->toBeTrue();
    $iterator->next();
    expect($iterator->valid())->toBeFalse();
});
