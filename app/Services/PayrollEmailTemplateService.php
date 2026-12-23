<?php

namespace App\Services;

use DOMDocument;
use DOMNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollEmailTemplateService
{
    public const TOKENS = ['nama_pegawai', 'id_pegawai', 'kantor', 'bulan', 'tahun'];

    public function defaults(): array
    {
        return [
            'header_title' => 'BKK Jateng · SIMPEG',
            'header_subtitle' => 'Informasi Penggajian Pegawai',
            'header_background' => '#17345b',
            'header_text_color' => '#ffffff',
            'button_color' => '#105de5',
            'body_background' => '#ffffff',
            'body_text_color' => '#1e293b',
            'subject' => 'Slip Gaji {{bulan}} {{tahun}} — {{nama_pegawai}}',
            'body' => '<p>Yth. Bapak/Ibu <strong>{{nama_pegawai}}</strong>,</p><p>Terlampir slip gaji Anda untuk periode <strong>{{bulan}} {{tahun}}</strong>.</p><p>ID Pegawai: {{id_pegawai}}<br>Kantor: {{kantor}}</p><p>Silakan periksa rincian pada lampiran PDF. Slip juga dapat dilihat melalui menu Files di SIMPEG.</p><p>Jika terdapat pertanyaan, silakan menghubungi pengelola payroll.</p>',
            'button_enabled' => false,
            'button_label' => 'Lihat Slip di SIMPEG',
            'signature' => "Hormat kami,\nTim Payroll PT BPR BKK Jateng (Perseroda)",
        ];
    }

    public function saved(): array
    {
        $content = DB::table('payroll_email_templates')->where('id', 1)->value('content');

        return $content ? $this->clean(json_decode($content, true)) : $this->defaults();
    }

    public function clean(array $template): array
    {
        $result = [
            'subject' => trim(preg_replace('/[\r\n]+/u', ' ', strip_tags($template['subject'] ?? ''))),
            'body' => $this->sanitize($template['body'] ?? ''),
            'button_enabled' => filter_var($template['button_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'button_label' => trim(strip_tags($template['button_label'] ?? '')),
            'signature' => trim(strip_tags($template['signature'] ?? '')),
        ];
        $defaults = $this->defaults();
        foreach (['header_title' => 120, 'header_subtitle' => 180] as $key => $limit) {
            $result[$key] = trim(preg_replace('/[\r\n]+/u', ' ', strip_tags((string) (array_key_exists($key, $template) ? $template[$key] : $defaults[$key]))));
            if (($key === 'header_title' && $result[$key] === '') || mb_strlen($result[$key]) > $limit) {
                throw ValidationException::withMessages(['template.'.$key => 'Teks header tidak valid atau terlalu panjang.']);
            }
        }
        foreach (['header_background', 'header_text_color', 'button_color', 'body_background', 'body_text_color'] as $key) {
            $color = $template[$key] ?? $defaults[$key];
            if (! is_string($color) || ! preg_match('/^#[0-9a-fA-F]{6}$/D', $color)) {
                throw ValidationException::withMessages(['template.'.$key => 'Warna harus berupa kode HEX, contoh #17345b.']);
            }
            $result[$key] = strtolower($color);
        }
        if ($result['subject'] === '' || trim(strip_tags($result['body'])) === '') {
            throw ValidationException::withMessages(['template' => 'Subjek dan isi email wajib diisi.']);
        }
        if ($result['button_enabled'] && $result['button_label'] === '') {
            throw ValidationException::withMessages(['template.button_label' => 'Teks tombol wajib diisi saat tombol email diaktifkan.']);
        }
        preg_match_all('/\{\{\s*([^{}]+?)\s*\}\}/u', implode(' ', $result), $matches);
        if (array_diff($matches[1], self::TOKENS)) {
            throw ValidationException::withMessages(['template' => 'Variabel template tidak dikenal. Gunakan tombol variabel yang tersedia.']);
        }

        return $result;
    }

    public function sanitize(string $html): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $walk = function (DOMNode $node) use (&$walk): string {
            if ($node->nodeType === XML_TEXT_NODE) {
                return htmlspecialchars($node->textContent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                return '';
            }
            $tag = strtolower($node->nodeName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'svg', 'math', 'template'], true)) {
                return '';
            }
            $inside = '';
            foreach ($node->childNodes as $child) {
                $inside .= $walk($child);
            }
            if (! in_array($tag, ['p', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'br', 'a'], true)) {
                return $inside;
            }
            if ($tag === 'br') {
                return '<br>';
            }
            $attributes = '';
            if ($tag === 'a') {
                $href = trim($node->getAttribute('href'));
                if (preg_match('~^(https?://|mailto:)[^\s]+$~i', $href)) {
                    $attributes = ' href="'.htmlspecialchars($href, ENT_QUOTES, 'UTF-8').'" rel="noopener noreferrer"';
                }
            }

            return '<'.$tag.$attributes.'>'.$inside.'</'.$tag.'>';
        };

        return $walk($document->documentElement);
    }

    public function render(array $template, array $person, int $year, int $month): array
    {
        $template = $this->clean($template);
        $months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $values = array_combine(self::TOKENS, [$person['employee_name'], $person['employee_id'], $person['office_name'] ?? '', $months[$month - 1], (string) $year]);
        foreach ($template as $key => &$text) {
            if (! is_string($text)) {
                continue;
            }
            $text = preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/u', fn ($match) => $key === 'body' ? e($values[$match[1]]) : $values[$match[1]], $text);
        }

        $template['subject'] = preg_replace('/[\r\n]+/u', ' ', $template['subject']);

        return $template;
    }
}
