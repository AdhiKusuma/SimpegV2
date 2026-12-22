<?php

namespace App\Services;

/** Parses only the machine-readable DSN part (RFC 3464), never human email text. */
class PayrollDeliveryReport
{
    public function fields(string $text): array
    {
        $text = preg_replace('/\r?\n[ \t]+/', ' ', $text);
        $fields = [];
        foreach (preg_split('/\r?\n/', $text) as $line) {
            if (preg_match('/^([A-Za-z][A-Za-z0-9-]*):\s*(.*)$/', $line, $match)) {
                $key = strtolower($match[1]);
                // Ambiguous duplicate fields fail closed rather than selecting an arbitrary value.
                $fields[$key] = array_key_exists($key, $fields) ? '' : trim($match[2]);
            }
        }

        return $fields;
    }

    public function parse(string $dsn, string $originalHeaders): array
    {
        if (strlen($dsn) > 65536 || strlen($originalHeaders) > 65536) {
            return [];
        }
        $messageId = trim($this->fields($originalHeaders)['message-id'] ?? '', "<> \t\r\n");
        if (! preg_match('/^simpeg-payroll\.[a-f0-9-]{36}@[a-z0-9.-]+$/i', $messageId)) {
            return [];
        }
        $reports = [];
        foreach (preg_split('/\r?\n\s*\r?\n/', trim($dsn)) as $block) {
            $fields = $this->fields($block);
            $action = strtolower($fields['action'] ?? '');
            $code = $fields['status'] ?? '';
            if (! in_array($action, ['failed', 'delayed'], true) || ! preg_match('/^[45]\.\d{1,3}\.\d{1,3}$/', $code)) {
                continue;
            }
            if (($action === 'failed' && $code[0] !== '5') || ($action === 'delayed' && $code[0] !== '4')) {
                continue;
            }
            $recipient = $fields['final-recipient'] ?? '';
            if (! preg_match('/^rfc822;\s*(.+)$/i', $recipient, $match) || ! filter_var(trim($match[1]), FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $reports[] = ['message_id' => $messageId, 'email' => strtolower(trim($match[1])), 'status' => $action === 'failed' ? 'bounced' : 'delayed', 'code' => $code, 'note' => $this->reason($code, $action === 'delayed')];
        }

        return $reports;
    }

    public function reason(string $code, bool $delayed = false): string
    {
        $reason = match (substr($code, 1)) {
            '.2.2' => 'Inbox penerima penuh',
            '.1.1' => 'Alamat penerima tidak ditemukan',
            '.2.1' => 'Mailbox penerima tidak aktif',
            '.3.4' => 'Ukuran email melebihi batas server penerima',
            default => str_starts_with(substr($code, 1), '.7.') ? 'Ditolak kebijakan server penerima' : 'Server melaporkan kegagalan pengantaran',
        };

        return ($delayed ? 'Tertunda — ' : 'Gagal diantar — ').$reason.' ('.$code.').';
    }
}
