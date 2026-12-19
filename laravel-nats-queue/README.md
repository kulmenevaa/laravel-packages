# laravel-packages/laravel-nats-queue

`local/laravel-nats-queue` — драйвер очередей Laravel на NATS JetStream.
Пакет сохраняет обычные `dispatch()`, `delay()`, уведомления и `queue:work`.

## Что внутри

- `Local\LaravelNats\NatsServiceProvider` регистрирует драйвер через Laravel package discovery.
- `Local\LaravelNats\Queue\NatsQueue` публикует, резервирует и подтверждает задания через JetStream.
- `Local\LaravelNats\Queue\NatsJob` передаёт Laravel исходный payload и номер попытки.

## Требования

- PHP 8.2+
- Laravel 12 для новой установки. `composer.json` также допускает Laravel 11 для существующих приложений.
- NATS Server 2.15+ с JetStream и постоянным диском

## Установка в проект

В `composer.json` приложения добавьте `path`-репозиторий. Путь задаётся относительно файла приложения.

```json
{
    "repositories": [
        { "type": "path", "url": "../laravel-packages/laravel-nats-queue" }
    ]
}
```

```shell
composer require local/laravel-nats-queue:@dev
```

## Настройка

В `.env` приложения задайте подключение и параметры очереди.

```dotenv
QUEUE_CONNECTION=nats
NATS_HOST=127.0.0.1
NATS_PORT=4222
NATS_USER=
NATS_PASS=
NATS_TIMEOUT=1
NATS_QUEUE=default
NATS_QUEUE_STREAM_PREFIX=MY_PROJECT_JOBS
NATS_QUEUE_SUBJECT_PREFIX=my-project.jobs
NATS_QUEUE_RETRY_AFTER=900
NATS_QUEUE_REPLICAS=1
```

`queue.connections.nats` регистрируется автоматически. `QUEUE_CONNECTION=nats`
выбирает его как подключение по умолчанию. В общем NATS account задайте каждому
приложению и окружению свои `stream_prefix` и `subject_prefix`.

При необходимости опубликуйте настройки:

```bash
php artisan vendor:publish --tag=nats-queue-config
```

Файл `config/nats-queue.php` содержит значения по умолчанию. Настройки из
`config/queue.php` имеют приоритет для конкретного подключения:

```php
'connections' => [
    'nats' => [
        'driver' => 'nats',
        'stream_prefix' => 'MY_PROJECT_JOBS',
        'subject_prefix' => 'my-project.jobs',
    ],
    'nats-imports' => [
        'driver' => 'nats',
        'host' => env('IMPORTS_NATS_HOST', '127.0.0.1'),
        'port' => 4222,
        'stream_prefix' => 'IMPORT_JOBS',
        'subject_prefix' => 'imports.jobs',
        'queue' => 'imports',
        'retry_after' => 1800,
    ],
],
```

Параметры `host`, `port`, `user`, `pass` и `timeout` задаются для каждого подключения.
Используйте доверенную сеть для соединения с NATS. Настройки проверки TLS-сертификата
пакет через `config/nats-queue.php` не предоставляет.

## Использование

```php
ProcessReport::dispatch($reportId);
ProcessReport::dispatch($reportId)->onQueue('reports')->delay(now()->addMinutes(5));
ImportData::dispatch()->onConnection('nats-imports');
```

```bash
php artisan queue:work nats --queue=default,reports --tries=3 --timeout=660
php artisan queue:work nats-imports --tries=3 --timeout=1500
php artisan queue:monitor nats:default,nats:reports
php artisan queue:retry <failed-job-id>
```

`retry_after` и `timeout` должны быть положительными. `retry_after` должен превышать
`--timeout` воркера и таймауты отдельных заданий.
После изменения конфигурации пересоберите config cache и перезапустите процессы.

## Гарантии и поведение

- Для каждой очереди создаются файловый WorkQueue-стрим и общий durable
  pull-consumer с именем очереди: `default`, `notifications`, `sync`.
  Имена стримов: `<stream_prefix>_<queue>`, например `MY_PROJECT_JOBS_notifications`.
  Запрещённые в именах JetStream символы экранируются через percent encoding:
  `emails.urgent` превращается в `emails%2Eurgent`. Subjects сохраняют hex-кодирование.
- Отправка указывает ожидаемый стрим и ждёт PubAck. При потере ответа повторная
  отправка использует тот же `Nats-Msg-Id`. `queue:retry` создаёт новый transport ID.
- По умолчанию отправка внутри транзакции происходит после commit; rollback
  отменяет отправку. Можно использовать стандартный `beforeCommit()` Laravel.
- `delay()` хранится в планировщике JetStream и не расходует попытки до первой
  доставки. Готовые и отложенные задания не имеют срока хранения.
- `release()` и backoff используют delayed NAK. Отложенные повторы не блокируют
  выдачу готовых заданий при накоплении 1000 неподтверждённых сообщений. Число попыток берётся из
  JetStream delivery count, включая повторную доставку после аварии воркера.
- Лимиты попыток, `failed()` и сохранение ошибок выполняет Laravel. Настройки
  `queue.failed` и `queue.batching` остаются в приложении.
- Ошибка или удаление consumer сбрасывает локальный кеш топологии: следующая
  операция заново объявляет stream/consumer. Отсутствующий consumer не считается
  пустой очередью. Удаление consumer сбрасывает его счётчики доставок на сервере.
- Удаление ждёт подтверждения ACK. На время исполнения задания соединение
  закрывается; для ACK/NAK создаётся новое, чтобы долгие задания не зависели
  от heartbeat простаивающего сокета. Сокет закрывается без отправки `UNSUB`,
  чтобы ошибка очистки соединения не скрывала результат обработки.
- `Queue::size()` учитывает готовые, отложенные и выполняемые задания;
  `queue:clear` очищает указанную очередь, включая задержки.

Доставка — at least once. Авария или потеря подтверждения могут привести к
повторному выполнению; побочные эффекты заданий должны быть идемпотентны.
Сохранность очереди зависит от диска JetStream. Для `replicas=3` нужен кластер
из трёх серверов NATS.

## Обновление имён очередей со старой версии

В старой версии стримы назывались `<stream_prefix>_<bin2hex(queue)>`, а consumer —
`worker`. Перед обновлением остановите производителей и дождитесь обработки всех
старых заданий, включая отложенные и выполняемые. После остановки старых воркеров
убедитесь, что в старых стримах нет сообщений и неподтверждённых доставок, затем
удалите только эти пустые стримы. Новая версия создаст очереди с читаемыми именами
при первом обращении. Непустые стримы удалять нельзя: это удалит задания.

## Переход с другого драйвера

Приостановите производителей на время переключения, завершите текущие задания
старых воркеров, настройте NATS у FPM/CLI/scheduler/workers и пересоберите config
cache. После запуска новых воркеров обработайте остаток старой очереди отдельными
воркерами с явным подключением, например `queue:work database`. Пакет не переносит
строки `jobs` автоматически. Не удаляйте старое хранилище до обработки остатка,
включая задержанные и зарезервированные задания.

## Разработка и тесты

```bash
composer install
composer test-unit
composer test
```

Без `NATS_QUEUE_TEST_PORT` интеграционные тесты пропускаются. Для полного прогона
запустите отдельный сервер:

```bash
docker run --rm -p 127.0.0.1:14222:4222 nats:2.15.2-alpine --jetstream
NATS_QUEUE_TEST_PORT=14222 composer test
```

Тесты работают через Orchestra Testbench.
Каждый интеграционный тест создаёт уникальные стримы и удаляет их после проверки.
Для удалённого изолированного сервера доступен `NATS_QUEUE_TEST_HOST`.

Протокол задержек: [NATS ADR-51](https://github.com/nats-io/nats-architecture-and-design/blob/main/adr/ADR-51.md).
