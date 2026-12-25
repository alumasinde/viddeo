-- Raw payment-provider callbacks, kept for reconciliation and idempotency.
CREATE TABLE payment_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    provider VARCHAR(30) NOT NULL,
    event_type VARCHAR(60) NOT NULL,
    reference VARCHAR(191) NULL,
    payment_id BIGINT UNSIGNED NULL,
    payload JSON NOT NULL,
    outcome VARCHAR(30) NULL,
    ip_address VARCHAR(45) NULL,
    created_at DATETIME NOT NULL,
    KEY idx_payment_events_ref (provider, reference),
    KEY idx_payment_events_payment (payment_id),
    CONSTRAINT fk_pe_payment FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
