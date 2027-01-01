<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 旧GAS版の PendingCases を見出しと値がずれたまま取り込んだ行を直す（ImportLegacyData::fixShiftedColumns 参照）。
 * ずれた行は source_file_id に報告書URL、report_url に "pending"、review_note に元PDFのURLが入っている。
 * 承認・却下の状態と、画面で書いたメモはそのまま残す。
 */
return new class extends Migration
{
    public function up(): void
    {
        $isUrl = fn (?string $v) => $v !== null && str_starts_with($v, 'http');

        DB::table('trouble_cases')->where('source_file_id', 'like', 'http%')
            ->select(['id', 'source_file_id', 'source_url', 'report_url', 'quote_url', 'review_note'])
            ->get()->each(function ($c) use ($isUrl) {
                $pdfUrl = $c->source_file_id;
                $fileId = preg_match('#/d/([\w\-]+)#', $pdfUrl, $m) ? $m[1] : null;
                DB::table('trouble_cases')->where('id', $c->id)->update([
                    'report_url' => $isUrl($c->report_url) ? $c->report_url : $pdfUrl,
                    'source_file_id' => $fileId,
                    'source_url' => $pdfUrl,
                    'quote_url' => $isUrl($c->quote_url) ? $c->quote_url : ($isUrl($c->source_url) && $c->source_url !== $pdfUrl ? $c->source_url : null),
                    'review_note' => $isUrl($c->review_note) && ! preg_match('/\s/', $c->review_note) ? null : $c->review_note,
                ]);
            });
    }

    public function down(): void {}
};
