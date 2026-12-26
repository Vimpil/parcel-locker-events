-- Text is compared byte by byte (utf8mb4_bin): parcel "KX-1" and parcel "kx-1" are two parcels.

-- One row per locker. `last_seq` is the last event whose effect is committed.
-- Workers lock this row, so one locker is processed by one worker at a time.
CREATE TABLE lockers (
    id           VARCHAR(20)       NOT NULL PRIMARY KEY,
    compartments SMALLINT UNSIGNED NOT NULL,
    token_hash   BINARY(32)        NOT NULL,
    last_seq     INT UNSIGNED      NOT NULL DEFAULT 0,
    -- When our own code fails for the next event of this locker, only this locker waits.
    failures     INT UNSIGNED      NOT NULL DEFAULT 0,
    retry_at     DATETIME(6)       NULL,
    last_error   VARCHAR(200)      NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

-- Everything a locker has told us. The primary key is what makes a repeat harmless.
CREATE TABLE inbox (
    locker_id   VARCHAR(20)  NOT NULL,
    seq         INT UNSIGNED NOT NULL,
    type        VARCHAR(40)  NOT NULL,
    body        JSON         NOT NULL,
    digest      BINARY(32)   NOT NULL,
    received_at DATETIME(6)  NOT NULL,
    outcome     ENUM ('applied', 'rejected') NULL,
    reason      VARCHAR(200) NULL,
    PRIMARY KEY (locker_id, seq),
    -- For the question "which lockers have something to do?". Lockers without waiting events cost nothing.
    KEY waiting (outcome, locker_id, seq),
    FOREIGN KEY (locker_id) REFERENCES lockers (id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE parcels (
    code        VARCHAR(32)       NOT NULL PRIMARY KEY,
    locker_id   VARCHAR(20)       NOT NULL,
    compartment SMALLINT UNSIGNED NOT NULL,
    recipient   VARCHAR(100)      NOT NULL,
    state       ENUM ('waiting', 'collected', 'removed') NOT NULL,
    -- Filled only while the parcel waits, so the unique key means "one parcel per compartment".
    occupies    VARCHAR(30) AS (IF(state = 'waiting', CONCAT(locker_id, '#', compartment), NULL)) STORED,
    UNIQUE KEY one_parcel_per_compartment (occupies),
    FOREIGN KEY (locker_id) REFERENCES lockers (id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

-- Messages we owe to other systems. Written in the same transaction as the change they announce.
CREATE TABLE outbox (
    id           BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT PRIMARY KEY,
    message_id   VARCHAR(80)       NOT NULL UNIQUE,
    topic        VARCHAR(40)       NOT NULL,
    body         JSON              NOT NULL,
    attempts     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME(6)       NOT NULL,
    finished     ENUM ('sent', 'gave_up') NULL,
    last_error   VARCHAR(200)      NULL,
    KEY due (finished, available_at, id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;
