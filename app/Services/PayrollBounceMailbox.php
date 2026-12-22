<?php

namespace App\Services;

use RuntimeException;

/** Read-only IMAPS. Fixed UID windows and part limits bound work and memory. */
class PayrollBounceMailbox
{
    private mixed $connection = null;

    private string $mailbox;

    public function open(array $config): array
    {
        if (! function_exists('imap_open')) {
            throw new RuntimeException('imap_extension_missing');
        }
        if (! preg_match('/^[a-zA-Z0-9.-]+$/', (string) $config['host']) || ! preg_match('/^[a-zA-Z0-9 _\/.\-]+$/', (string) $config['folder'])
            || $config['port'] < 1 || $config['port'] > 65535 || ! $config['username'] || ! $config['password']) {
            throw new RuntimeException('imap_configuration_invalid');
        }
        imap_timeout(IMAP_OPENTIMEOUT, 10);
        imap_timeout(IMAP_READTIMEOUT, 10);
        imap_timeout(IMAP_WRITETIMEOUT, 10);
        $this->mailbox = '{'.$config['host'].':'.$config['port'].'/imap/ssl/validate-cert}'.$config['folder'];
        $this->connection = @imap_open($this->mailbox, $config['username'], $config['password'], OP_READONLY, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
        if (! $this->connection) {
            throw new RuntimeException('imap_connection_failed');
        }
        $status = @imap_status($this->connection, $this->mailbox, SA_UIDNEXT | SA_UIDVALIDITY);
        if (! $status) {
            throw new RuntimeException('imap_read_failed');
        }

        return ['uid_validity' => (int) $status->uidvalidity, 'uid_next' => (int) $status->uidnext];
    }

    public function reports(int $first, int $last): iterable
    {
        // Even on a mailbox with millions of messages this range contains at most 50 UIDs.
        $overview = @imap_fetch_overview($this->connection, $first.':'.$last, FT_UID);
        if ($overview === false) {
            throw new RuntimeException('imap_read_failed');
        }
        foreach ($overview as $message) {
            // Ignore unusually large reports; do not download their body or attachments.
            if (($message->size ?? 0) > 262144) {
                continue;
            }
            $structure = @imap_fetchstructure($this->connection, $message->uid, FT_UID);
            if (! $structure) {
                throw new RuntimeException('imap_read_failed');
            }
            $parameters = [];
            foreach ($structure->parameters ?? [] as $parameter) {
                $parameters[strtolower($parameter->attribute)] = strtolower($parameter->value);
            }
            if ($structure->type !== 1 || strcasecmp($structure->subtype ?? '', 'REPORT') !== 0 || ($parameters['report-type'] ?? '') !== 'delivery-status') {
                continue;
            }
            $dsn = $headers = '';
            foreach ($structure->parts ?? [] as $index => $part) {
                $section = (string) ($index + 1);
                if ($part->type === 2 && strcasecmp($part->subtype ?? '', 'RFC822') === 0) {
                    // HEADER section only: never fetch the returned original PDF/body.
                    $headers = $this->fetch((int) $message->uid, $section.'.HEADER', 0);
                } elseif (($part->bytes ?? 0) <= 65536 && $part->type === 2 && strcasecmp($part->subtype ?? '', 'DELIVERY-STATUS') === 0) {
                    $dsn = $this->fetch((int) $message->uid, $section, (int) $part->encoding);
                } elseif (($part->bytes ?? 0) <= 65536 && $part->type === 0 && strcasecmp($part->subtype ?? '', 'RFC822-HEADERS') === 0) {
                    $headers = $this->fetch((int) $message->uid, $section, (int) $part->encoding);
                }
            }
            if ($dsn && $headers) {
                yield ['dsn' => $dsn, 'headers' => $headers];
            }
        }
    }

    private function fetch(int $uid, string $section, int $encoding): string
    {
        $body = @imap_fetchbody($this->connection, $uid, $section, FT_UID | FT_PEEK);
        if ($body === false) {
            throw new RuntimeException('imap_read_failed');
        }
        if (strlen($body) > 65536) {
            return '';
        }

        return match ($encoding) {
            3 => base64_decode($body, true) ?: '',
            4 => quoted_printable_decode($body),
            default => $body,
        };
    }

    public function close(): void
    {
        if ($this->connection) {
            @imap_close($this->connection);
            $this->connection = null;
        }
        if (function_exists('imap_errors')) {
            // Do not let IMAP errors leak mailbox credentials to shutdown logs.
            imap_errors();
            imap_alerts();
        }
    }
}
