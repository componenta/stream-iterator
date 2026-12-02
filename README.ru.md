# Componenta Stream Iterator

Итератор для порционного чтения потоков PSR-7 с заданным максимальным размером порции.

Используйте его для uploads, downloads, hashing, conversion и других streaming workflows, где не нужно загружать весь body в память.

## Установка

```bash
composer require componenta/stream-iterator
```

Требует `psr/http-message`.

## Связанные пакеты

| Пакет | Зачем нужен здесь |
|---|---|
| `psr/http-message` | `StreamIterator` читает PSR-7 `StreamInterface`. |
| `componenta/iterator` | Используйте `componenta/iterator`, если нужен повторный обход; `stream-iterator` хранит только текущий chunk. |
| `componenta/image-converter` | Потоки загрузок можно читать chunk-by-chunk перед обработкой медиа. |

## Использование

```php
use Componenta\Stdlib\StreamIterator;

$iterator = new StreamIterator($stream, bytesPerIteration: 1024);

foreach ($iterator as $offset => $chunk) {
    // $offset is the stream position where the chunk started.
}
```

## Контракт

`StreamIterator` реализует `Iterator` и `Stringable`.

Важное поведение:

- `current()` идемпотентен
- чтение происходит в `rewind()` и `next()`
- повторные вызовы `current()` не потребляют дополнительные bytes
- `key()` возвращает offset начала chunk
- `withStream()` возвращает итератор с другим потоком и пустой текущей порцией
- `withBytes()` копирует текущую порцию и использует общую с исходным итератором позицию потока
- неполные порции возвращаются отдельно, без объединения
- пустое чтение до конца потока возвращает пустую порцию с текущим смещением. Следующая порция может иметь то же смещение
- чтение большего числа байтов, чем запрошено, вызывает `RuntimeException`
- при ошибке перемотки или перехода текущая порция становится недействительной и очищается

`foreach` начинается с `rewind()` и требует поток с перемоткой и доступной позицией в байтах. Метод `next()` начинает чтение с текущей позиции потока. Неблокирующий поток обходится вручную по сигналам готовности к чтению. При сборе по смещениям следующая порция может заменить пустую порцию с тем же ключом.

Жизненным циклом потока управляет вызывающая сторона. Преобразование итератора в строку передаётся потоку и может изменить его позицию. Текущая порция итератора при этом сохраняется.

## Модель Памяти

Iterator держит только текущий chunk. Он не кеширует предыдущие chunks и не делает one-shot stream replayable. Если нужна replayable iteration, используйте `componenta/iterator`.
