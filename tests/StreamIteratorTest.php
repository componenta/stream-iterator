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

it('rejects non-positive chunk sizes', function (): void {
    expect(fn () => new StreamIterator(Stream::create('abc'), 0))
        ->toThrow(\RuntimeException::class);
});

it('rejects an empty non-EOF read and invalidates the previous chunk', function (): void {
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
