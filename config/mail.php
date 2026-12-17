<?php
/**
 * Platform mailbox (super admin only). Hostinger hPanel host defaults.
 * Passwords and secrets come from FOLIO_SMTP_PASS / FOLIO_MAIL_SECRET on the host only.
 */
return [
    'host' => getenv('FOLIO_SMTP_HOST') ?: 'smtp.hostinger.com',
    'port' => (int) (getenv('FOLIO_SMTP_PORT') ?: 465),
    'secure' => getenv('FOLIO_SMTP_SECURE') ?: 'ssl',
    'username' => getenv('FOLIO_SMTP_USER') ?: 'info@vellisys.com',
    'password' => (string) (getenv('FOLIO_SMTP_PASS') ?: ''),
    'from_email' => getenv('FOLIO_SMTP_FROM') ?: 'info@vellisys.com',
    'from_name' => getenv('FOLIO_SMTP_FROM_NAME') ?: 'VELLISYS',
    'pop_host' => getenv('FOLIO_POP_HOST') ?: 'pop.hostinger.com',
    'pop_port' => (int) (getenv('FOLIO_POP_PORT') ?: 995),
    'imap_host' => getenv('FOLIO_IMAP_HOST') ?: 'imap.hostinger.com',
    'imap_port' => (int) (getenv('FOLIO_IMAP_PORT') ?: 993),
    'secret' => (string) (getenv('FOLIO_MAIL_SECRET') ?: ''),
];
