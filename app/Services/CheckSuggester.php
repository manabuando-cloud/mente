<?php

namespace App\Services;

use App\Models\Machine;
use App\Models\TroubleCase;
use App\Support\CaseText;
use Illuminate\Support\Collection;

/**
 * 日常点検の項目を、その機械で実際に起きた故障から提案する。
 * 見る・測るだけで事前に気づける兆候に限る（電気部品の突然の故障などは日常点検では見つからない）。
 */
class CheckSuggester
{
    private const MAX = 5;

    /** 兆候 => [故障の文面, 項目名, どこを見るか, 種類, 単位] */
    private const SIGNS = [
        'oil' => ['/(?:オイル|油|グリス)[^。、]{0,6}(?:漏|滲|にじ|垂)|(?:漏れ|滲み)[^。、]{0,8}(?:オイル|油)/u', '油漏れ', '機械の下の床と、油圧ユニットのまわり', 'ok', null],
        'air' => ['/エアー?圧|空圧|エアー?[^。、]{0,3}漏|ガス漏|高圧にならず/u', 'エア圧', '機械の元圧の圧力計', 'number', 'MPa'],
        'coolant' => ['/冷却水|チラー|クーラント|水温|流量/u', 'チラーの水温', 'チラーの表示。水量が下限より上かも見る', 'number', '℃'],
        'water' => ['/水漏|水[^。、]{0,4}漏|結露/u', '水漏れ・結露', 'チラー・発振器・配管のまわり', 'ok', null],
        'cable' => ['/(?:ケーブル|ホース)[^。、]{0,10}(?:断線|損傷|擦|破|劣化|抜|緩|折|潰)|断線/u', 'ケーブル・ホースの擦れ・折れ', '動く部分のケーブルとホース', 'ok', null],
        'loose' => ['/緩み|緩んで|ボルト[^。、]{0,5}(?:折|外|緩)/u', 'ボルト・カバーの緩み', 'クランプ部・バックゲージ・カバー', 'ok', null],
        'noise' => ['/異音|振動|ガタ/u', '異音・振動', '電源投入から原点復帰までの音', 'ok', null],
        'optics' => ['/保護ガラス|保護レンズ|プロテクション|焼(?:け|き付)|黒点/u', '保護ガラスの汚れ・焼け', '加工ヘッドの保護ガラス', 'ok', null],
        'sensor' => ['/(?:センサ|反射|ライトバリア|リフレクタ)[^。、]{0,12}(?:汚|ずれ|ズレ)|光軸/u', 'センサー・反射板の汚れ', '安全センサーとブロックレーザーの表面', 'ok', null],
        'filter' => ['/フィルタ|目詰|詰ま/u', 'フィルターの目詰まり', 'エア・集塵機・制御盤のフィルター', 'ok', null],
        'dust' => ['/粉塵|集塵|煙|焦げ|燻/u', '集塵機の粉のたまり', '集塵機の粉受けと吸い込み口（火災の原因になる）', 'ok', null],
        'oil_low' => ['/(?:オイル|油|グリス)[^。、]{0,6}(?:不足|低下|切れ|量|面)|ルブリケ|給油|潤滑/u', '油量・グリス残量', '油面計とグリスカートリッジ', 'ok', null],
    ];

    /** @return list<array{label: string, hint: string, type: string, unit: ?string, count: int, last: ?array}> */
    public function for(Machine $machine): array
    {
        $cases = TroubleCase::whereIn('review_status', [TroubleCase::REVIEW_PUBLISHED, TroubleCase::REVIEW_PENDING])
            ->where('machine_id', $machine->id)->orderBy('date')->get()
            ->reject(fn ($c) => CaseText::isInspection($c));

        $found = collect(self::SIGNS)->map(function (array $s) use ($cases) {
            [$pattern, $label, $hint, $type, $unit] = $s;
            /** @var Collection<int, TroubleCase> $hits */
            $hits = $cases->filter(fn ($c) => preg_match($pattern, mb_convert_kana("{$c->symptom} {$c->cause}", 'asKV')));
            $last = $hits->last();

            return $hits->isEmpty() ? null : [
                'label' => $label, 'hint' => $hint, 'type' => $type, 'unit' => $unit,
                'count' => $hits->unique(fn ($c) => $c->date?->format('Y-m-d'))->count(),
                'last' => ['id' => $last->id, 'date' => $last->date?->format('Y-m-d'), 'symptom' => $last->symptom],
            ];
        })->filter()->sortByDesc('count')->take(self::MAX)->values()->all();

        return $found ?: [
            ['label' => '画面の警告・エラー表示', 'hint' => '操作画面に警告が残っていないか', 'type' => 'ok', 'unit' => null, 'count' => 0, 'last' => null],
            ['label' => '油・水の漏れ', 'hint' => '機械の下の床', 'type' => 'ok', 'unit' => null, 'count' => 0, 'last' => null],
            ['label' => '異音・振動', 'hint' => '電源投入から原点復帰までの音', 'type' => 'ok', 'unit' => null, 'count' => 0, 'last' => null],
        ];
    }
}
