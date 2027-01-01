<?php

namespace App\Support;

use App\Models\TroubleCase;

/**
 * 対応履歴の文面から、定期点検の記録か・やり残しがあるかを読み取る。
 * 2014〜2026年の実データ（履歴530件・確認待ち279件）の書き方に合わせて決めた規則。
 */
class CaseText
{
    private const PERIODIC = '/(?:年次|定期|保守|法定|半年|[0-9一二三半]+\s*(?:年|[ヶケカか箇]月))次?\s*(?:保守|定期)?\s*点検|オーバーホール/u';

    /** 点検は行われていない、または点検の話をしているだけのもの */
    private const NOT_DONE = '/発覚|指摘|中断|延期|中止|見積/u';

    private const NOT_PERIODIC = '/点検(?:時|口)|ケーブル|コネクタ/u';

    /** 日常点検で見つけた異常。定期点検の記録ではないので、次の期限を進めてはいけない */
    private const DAILY = '/日常点検|始業(?:前|時)?点検/u';

    private const ACTION_NEEDED = '/推奨|お勧め|おすすめ|手配中|手配して|手配いたし|部品を手配|入荷次第|部品入荷後|交換予定|交換を予定|対応予定|実施予定|取付予定|要交換|再訪問|未解決|未実施|追加調査が必要/u';

    private const WATCH = '/経過観察|様子見|様子を見/u';

    public static function isInspection(TroubleCase $c): bool
    {
        $text = self::norm($c->symptom);
        if ($text === '' || str_contains($text, '症状の記録なし')) {
            $text = self::norm($c->action); // 症状欄が空で、処置に「1年点検を実施」とだけあるもの
        }
        if (preg_match(self::NOT_DONE, $text) || preg_match(self::DAILY, $text)) {
            return false;
        }

        return preg_match(self::PERIODIC, $text) || (str_contains($text, '点検') && ! preg_match(self::NOT_PERIODIC, $text));
    }

    /**
     * やり残し（交換の推奨・部品待ち・様子見など）。
     *
     * @return array{kind: 'action'|'watch', text: string}|null text は該当する一文
     */
    public static function followUp(TroubleCase $c): ?array
    {
        foreach (['action' => self::ACTION_NEEDED, 'watch' => self::WATCH] as $kind => $pattern) {
            foreach ([$c->action, $c->note, $c->cause] as $field) {
                foreach (preg_split('/[。\n]+/u', self::norm($field), -1, PREG_SPLIT_NO_EMPTY) as $sentence) {
                    if (preg_match($pattern, $sentence)) {
                        return ['kind' => $kind, 'text' => trim($sentence)];
                    }
                }
            }
        }

        return $c->status === 'pending' ? ['kind' => 'action', 'text' => '状況が「対応中」のままです'] : null;
    }

    private static function norm(?string $v): string
    {
        $v = trim(mb_convert_kana((string) $v, 'asKV'));

        return preg_match('/^[—―\-ー]*$/u', $v) ? '' : $v;
    }
}
