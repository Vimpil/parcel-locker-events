# Parcel locker events

[![tests](https://github.com/Vimpil/parcel-locker-events/actions/workflows/tests.yml/badge.svg)](https://github.com/Vimpil/parcel-locker-events/actions/workflows/tests.yml)

Reliable event processing in plain PHP and SQL, shown on one small problem.

**Demonstration project.** The lockers, the messages and the data are invented. It was not built for a client and has never run in production.

## The problem

Parcel lockers stand in the street and report what happens to them: a parcel was placed, collected or removed. Their mobile connection is bad, so the reports

- arrive **more than once**, because a locker repeats a message until it gets an answer,
- arrive **late or in the wrong order**,
- and are processed by programs that can **crash at any moment**.

The people waiting for their parcels must still get the right message, and the list of parcels must still be correct.

Each locker numbers its events 1, 2, 3 and so on. That number is all the system needs.

## How it works

```mermaid
flowchart LR
    L[Locker] -- "POST, repeated until 2xx" --> R["Receiver<br>stores, nothing else"]
    R --> I[(inbox)]
    subgraph T["one transaction for each event"]
        P["Processor<br>one locker, next number"] --> S[("parcels")] & Q[("last_seq")] & O[(outbox)]
    end
    I --> P
    O --> Y["Relay<br>claims, sends, records"] -- "at least once, same id" --> X[Other systems]
    H((Person)) -. "status, skip, resend" .-> T
```

| Situation | What happens | Where |
|---|---|---|
| Same event again | Recognized by its primary key `(locker, number)`; answered with 200 | `Receiver` |
| Same number, different content | Refused with 409. The locker has a fault, and guessing would hide it | `Receiver` |
| Event 3 arrives before event 2 | It waits. Other lockers continue | `Processor` |
| Event 2 never arrives | That locker stops, and `bin/lockers status` shows it. A person decides to `skip` it | `Operations` |
| Event contradicts what we know | Recorded as rejected with a reason; later events continue | `Processor` |
| Our own code fails for an event | The event is kept. Its locker pauses, longer each time up to five minutes, and all other lockers continue | `Processor` |
| Two workers fail at the same event, or one fails late | The failure is counted once, and only if nothing has happened to this locker since | `Processor` |
| Our database is down | 503, so the locker repeats. Never a 2xx for something that is not stored | `public/index.php` |
| Two workers want the same locker | One gets it, the other takes a different locker (`SKIP LOCKED`) | `Processor` |
| One locker sends much more than the others | Each locker gets one turn, then the next one | `Processor` |
| Crash during processing | Effect, position and outgoing message are in one transaction: all or nothing | `Processor` |
| Receiver of our messages is down | Retried with growing pauses, given up after eight attempts, and kept. A person can `resend` it | `Relay` |
| Crash after sending, before noting it | The message is sent again **with the same id** | `Relay` |

The last row is the honest limit of this design. A database and a remote system cannot commit together, so "exactly once" delivery is not offered. Messages are sent at least once, and the receiver can recognize a repeat by its id.

### Decisions

- **Store first, process later.** The locker gets its answer after one insert. A processing error cannot make it repeat a message we already have.
- **Insert, then look.** Checking for a repeat before inserting leaves a moment in which two copies both find nothing. The unique key has no such moment.
- **No transaction stays open during a network call.** The relay claims a message for 30 seconds, sends it, then records the result. If the relay dies, the claim runs out by itself.
- **The database guards the rule "one parcel in a compartment"** with a unique key on a generated column. No code path can forget it.
- **An answer is a promise.** For a locker, 2xx means "stored, you may forget it". So the endpoint sets 503 before it does anything else, and only a finished insert changes that.
- **Defects and contradictions are different things.** A contradiction is the locker's fault and will never get better, so the event is rejected. A defect is our fault, so the event waits for the repaired code.
- **Skipping is a decision of a person,** recorded in the inbox. If the missing event arrives later after all, it is refused with 409 instead of being applied in the wrong order.
- **Each locker has a secret token.** The database keeps only its hash.
- **No framework and no message broker.** They would hide the part this project is about. With a broker, the inbox and the outbox would still be needed.

## Try it

You need PHP 8.3 or newer with `pdo_mysql`, Composer, and Docker for the database.

```bash
docker compose up -d --wait
composer install
bin/lockers install
bin/lockers demo
php -S 127.0.0.1:8080 public/index.php
```

In a second terminal, send event 2 before event 1:

```bash
curl -H 'Authorization: Bearer demo' http://127.0.0.1:8080/lockers/A1/events -d '{"seq":2,"type":"parcel.collected","body":{"parcel":"KX-1"}}'
bin/lockers work --once
bin/lockers status
curl -H 'Authorization: Bearer demo' http://127.0.0.1:8080/lockers/A1/events -d '{"seq":1,"type":"parcel.placed","body":{"parcel":"KX-1","compartment":3,"recipient":"mia@example.org"}}'
bin/lockers work --once
```

The first `work` does nothing, and `status` explains why. The second `work` applies both events in the right order and prints two messages.

To see how a locker experiences a failure, stop the database and send an event: `docker compose stop`, then `curl -i ...`. The answer is 503.

## Tests

```bash
composer test
composer analyse
composer sabotage
```

The tests use a real database, because locks and unique keys are the subject. They only run on a database whose name ends in `_test`; `docker compose` creates one.

- **`CrashTest`** starts three receivers and four workers as separate processes. It sends 360 events shuffled and repeated, and kills workers with `SIGKILL` at random points. The result must equal that of a short model which applies the events in order in memory. Every run prints its seed, and `CRASH_SEED=… composer test` uses the same events and choices again. The timing between processes still varies.
- **`HttpTest`** talks to a real web server that is set up to print errors, also without a database and without a table.
- **`composer sabotage`** removes 21 safeguards one at a time, for example the row lock, the lease or the 503, and checks that the tests notice each one.

Last local run, 26 December 2026: 45 tests on MariaDB 10.11 and 11.4 and on MySQL 8.0 and 8.4, all passed, with PHP 8.3. PHP 8.4 and 8.5 were each tried with two of these servers or more. All 21 deliberate defects were noticed. The crash test ran 40 times, ten times on each server: 1,390 workers killed, 1,818 messages, 72 of them sent more than once, and every result was correct. The steps of the GitHub Actions workflow were run in containers with the program `act`, for PHP 8.3, 8.4 and 8.5. On 26 December 2026 the workflow also passed on GitHub.

## What a review found

The first version passed all its tests and still had these defects. Each has a test now.

- **A lost event.** When the database was down, PHP printed the error and answered **200**. The locker would have taken this for "stored" and forgotten the event. That is the worst answer this endpoint can give.
- **One event could stop all lockers.** If our code failed for one event, every worker met the same event again and again, and nobody processed the others.
- **No way out of a gap.** `gaps` showed that an event was missing, but nobody could decide to continue without it.
- **A slow relay could disturb a faster one.** When sending took longer than the lease and then failed, it shortened the claim of the relay that had taken over.
- **Workers in each other's way,** see [Throughput](#throughput).
- **A healthy locker reported as broken.** A failed attempt gives the locker back before its pause is written. If another worker succeeded in this moment, the late note still marked the locker, and `status` named it until its next event. Two workers that failed together counted one failure twice. No parcel or message was affected. Now the note is written only if position and counter are still those that the failed worker saw.
- **Smaller ones:** a number like `1e999` in the body caused an error on every repetition; the pause between attempts could grow beyond what an integer holds; `KX-1` and `kx-1` counted as the same parcel.

## Throughput

One virtual machine with four processor cores, MariaDB 11.4 in the same machine, every commit written to disk. 3,000 events from 100 lockers. Middle of three runs, with the smallest and largest value.

| Registered lockers | Workers | Events applied per second |
|---:|---:|---:|
| 100 | 1 | 663 (658 to 784) |
| 100 | 2 | 1,402 (1,325 to 1,435) |
| 100 | 4 | 2,806 (2,596 to 2,904) |
| 10,000 | 1 | 722 (638 to 746) |
| 10,000 | 4 | 2,926 (2,513 to 3,283) |

One sender delivered 2,100 to 4,100 events per second. These numbers belong to this machine. What carries over is the shape: more workers help, and lockers that have nothing to report cost nothing.

**It was not like that before the measurement.** Searching and locking were one query. It locked every locker that it passed, so with 10,000 lockers one worker was only half as fast (344 per second), and further workers found everything locked and stopped although 17 events were waiting. It also always began with the first locker, so a busy one could keep the others waiting. Now a worker first looks without locking, takes a list of lockers, and then locks one at a time and checks again.

```bash
DB_DSN='mysql:host=127.0.0.1;port=3306;dbname=lockers_test' php experiments/throughput.php
```

## Settings

| Variable | Default | Meaning |
|---|---|---|
| `DB_DSN` | `mysql:host=127.0.0.1;port=3306;dbname=lockers;charset=utf8mb4` | The database |
| `DB_USER`, `DB_PASSWORD` | `lockers` | An empty value counts as a value |

A real `send` function replaces the one in `bin/lockers`, which only prints. The claim time (30 s), the number of attempts (8) and the pauses are arguments of `Relay`. The claim must be longer than the longest time that sending can take.

## Limits

- The token travels with each request, so the endpoint needs HTTPS in front of it. There is no limit for failed attempts.
- Messages of one locker can leave in a different order after a retry. The message id contains the event number, so a receiver can sort them.
- An event that kills the whole PHP process, for example by using up its memory, is not counted as a failure. Its locker is not paused, so it would kill the next worker too.
- `status` has to be called by something, for example a cron job that reacts to its exit code. Nothing here sends an alarm.
- When a worker loses its connection to the database, it stops. Something like systemd has to start it again.
- Nothing deletes old inbox and outbox rows. Inbox rows must be kept for as long as a locker might repeat them. They contain the address of the recipient, so a real system also needs a rule for when personal data is removed.
- One database. What happens when a replica takes over was not tested.

**Worth doing next:** remove old rows in batches, count an attempt before it begins so that an event which kills the process is paused too, and limit wrong tokens.

## Background

The parcel service and its data are synthetic, written for this project. The patterns are public knowledge: see [Transactional outbox](https://microservices.io/patterns/data/transactional-outbox.html), [Idempotent consumer](https://microservices.io/patterns/communication-style/idempotent-consumer.html) and the MariaDB manual on [`SKIP LOCKED`](https://mariadb.com/kb/en/select/).

[MIT license](LICENSE)

## License

[MIT](LICENSE)
