ALTER TABLE training_editions ADD COLUMN IF NOT EXISTS payment_policy VARCHAR(16) NOT NULL DEFAULT 'inherit';
ALTER TABLE payments ADD COLUMN IF NOT EXISTS stripe_intent_ref VARCHAR(255) GENERATED ALWAYS AS (CASE WHEN provider = 'stripe' THEN provider_reference ELSE NULL END) STORED;
ALTER TABLE payments ADD UNIQUE INDEX IF NOT EXISTS payments_stripe_intent_unique (stripe_intent_ref);

INSERT INTO payment_methods (brand_id,code,label,adapter_class,enabled,display_order,config_json)
SELECT b.id,'stripe','Pay by card','Haleef\\Payments\\StripePaymentMethod',0,20,JSON_OBJECT()
FROM brands b WHERE b.code='haleef-learning' AND NOT EXISTS
    (SELECT 1 FROM payment_methods p WHERE p.brand_id=b.id AND p.code='stripe');

CREATE TABLE IF NOT EXISTS stripe_checkouts (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    session_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
    live_mode TINYINT(1) NOT NULL,
    expires_unix BIGINT UNSIGNED NOT NULL,
    return_origin VARCHAR(255) NOT NULL,
    review_reason VARCHAR(80) NULL,
    CONSTRAINT stripe_checkout_order_fk FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stripe_payment_email_jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payment_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('confirmation','customer_review','ops_review') NOT NULL,
    recipient VARCHAR(190) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    status ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    provider_id VARCHAR(255) NULL,
    UNIQUE KEY stripe_email_payment_kind_unique (payment_id, kind),
    KEY stripe_email_queue_idx (status, available_at),
    CONSTRAINT stripe_email_payment_fk FOREIGN KEY (payment_id) REFERENCES payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
