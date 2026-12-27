-- Store the complete raw message headers for header-based features
-- (List-Unsubscribe per RFC 8058, header inspection).

ALTER TABLE email_messages
    ADD COLUMN raw_headers MEDIUMTEXT DEFAULT NULL AFTER message_id;
