<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class PayrollBounceService
{
    public function __construct(private PayrollDeliveryReport $parser, private PayrollBounceMailbox $mailbox) {}

    public function available(): bool
    {
        return Schema::hasTable('payroll_email_bounce_state');
    }

    /** Matching both opaque original Message-ID and recipient avoids matching by email alone. */
    public function record(string $dsn, string $headers): int
    {
        $changed = 0;
        foreach ($this->parser->parse($dsn, $headers) as $report) {
            $changed += DB::transaction(function () use ($report): int {
                DB::table('payroll_email_dispatch_state')->where('id', 1)->lockForUpdate()->first();
                $recipient = DB::table('payroll_email_recipients')->where('message_id', $report['message_id'])
                    ->whereRaw('LOWER(email) = ?', [$report['email']])->lockForUpdate()->first();
                if (! $recipient || ! in_array($recipient->status, ['processing', 'accepted', 'uncertain', 'delayed'], true)) {
                    return 0;
                }
                if ($recipient->status === $report['status'] && $recipient->delivery_code === $report['code']) {
                    return 0;
                }

                return DB::table('payroll_email_recipients')->where('id', $recipient->id)->update([
                    'status' => $report['status'], 'note' => $report['note'], 'delivery_code' => $report['code'], 'delivery_reported_at' => now(), 'updated_at' => now(),
                ]);
            });
        }

        return $changed;
    }

    public function sync(): array
    {
        $config = config('payroll-mail.bounce');
        if (! $config['enabled']) {
            return ['status' => 'disabled', 'updated' => 0];
        }
        if (! $this->available()) {
            throw new RuntimeException('bounce_migration_missing');
        }
        $lock = Cache::lock('payroll-mail-bounce-sync', 1800);
        if (! $lock->get()) {
            return ['status' => 'busy', 'updated' => 0];
        }
        try {
            DB::table('payroll_email_bounce_state')->where('id', 1)->update(['checked_at' => now()]);
            $state = DB::table('payroll_email_bounce_state')->find(1);
            $mailboxKey = hash('sha256', json_encode([$config['host'], $config['port'], $config['username'], $config['folder']]));
            $metadata = $this->mailbox->open($config);
            // Bootstrap/reset scans the last 500 UIDs; subsequent windows resume durably.
            $cursor = $state->mailbox_key === $mailboxKey && (int) $state->uid_validity === $metadata['uid_validity']
                ? (int) $state->last_uid : max(0, $metadata['uid_next'] - 501);
            $last = min($cursor + 50, $metadata['uid_next'] - 1);
            $updated = 0;
            if ($last > $cursor) {
                foreach ($this->mailbox->reports($cursor + 1, $last) as $report) {
                    $updated += $this->record($report['dsn'], $report['headers']);
                }
            }
            DB::table('payroll_email_bounce_state')->where('id', 1)->update([
                'mailbox_key' => $mailboxKey, 'uid_validity' => $metadata['uid_validity'], 'last_uid' => max($cursor, $last), 'succeeded_at' => now(), 'error_code' => null,
            ]);

            return ['status' => 'ok', 'updated' => $updated];
        } catch (Throwable $error) {
            $code = in_array($error->getMessage(), ['imap_extension_missing', 'imap_configuration_invalid', 'imap_connection_failed', 'imap_read_failed'], true) ? $error->getMessage() : 'bounce_processing_failed';
            DB::table('payroll_email_bounce_state')->where('id', 1)->update(['error_code' => $code]);
            // Deliberately discard raw IMAP exceptions and server content.
            throw new RuntimeException($code);
        } finally {
            $this->mailbox->close();
            $lock->release();
        }
    }
}
