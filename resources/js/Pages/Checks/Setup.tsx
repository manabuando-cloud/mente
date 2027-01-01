import { Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import type { Machine } from '@/types';

type Item = { id?: number; label: string; hint: string | null; type: 'ok' | 'number'; unit: string | null; min: number | string | null; max: number | string | null };
type Suggestion = Pick<Item, 'label' | 'hint' | 'type' | 'unit'> & { count: number; last: { id: string; date: string | null; symptom: string } | null };
const MAX = 8;

export default function CheckSetup({ machine, intervalDays, items, suggestions }: { machine: Machine; intervalDays: number | null; items: Item[]; suggestions: Suggestion[] }) {
    const form = useForm<{ interval_days: number | null; items: Item[] }>({ interval_days: intervalDays ?? 1, items });
    const errors = form.errors as Record<string, string | undefined>;
    const rows = form.data.items;
    const setRow = (n: number, patch: Partial<Item>) => form.setData('items', rows.map((r, i) => (i === n ? { ...r, ...patch } : r)));
    const add = (i: Item) => form.setData('items', [...rows, i]);
    const move = (n: number) => form.setData('items', rows.map((r, i) => (i === n - 1 ? rows[n] : i === n ? rows[n - 1] : r)));
    const unused = suggestions.filter((s) => !rows.some((r) => r.label === s.label));
    const url = `/checks/${encodeURIComponent(machine.id)}/setup`;

    return (
        <AppLayout title="日常点検の設定">
            <p className="text-lg font-bold">{machine.name}</p>
            <p className="mb-5 text-sm text-muted">項目は3〜5個がおすすめです。多いほど、見ないで○を付ける点検になりやすくなります。</p>

            {unused.length > 0 && (
                <section className="mb-6">
                    <h2 className="mb-2 font-bold">この機械の過去の故障から提案</h2>
                    <div className="card divide-y divide-line">
                        {unused.map((s) => (
                            <div key={s.label} className="flex flex-wrap items-center gap-3 p-3 text-sm">
                                <div className="min-w-56 flex-1">
                                    <div className="font-semibold">
                                        {s.label}
                                        {s.type === 'number' && <span className="ml-2 chip">数値 {s.unit}</span>}
                                    </div>
                                    <div className="text-xs text-muted">
                                        {s.last ? (
                                            <>
                                                関係する故障 {s.count}回 ／ 最近{' '}
                                                <Link href={`/cases/${s.last.id}`} className="text-accent-ink hover:underline">
                                                    {s.last.date} {s.last.symptom.slice(0, 40)}
                                                </Link>
                                            </>
                                        ) : (
                                            '関係する故障の記録が無いため、一般的な項目です'
                                        )}
                                    </div>
                                </div>
                                <button className="btn" disabled={rows.length >= MAX} onClick={() => add({ label: s.label, hint: s.hint, type: s.type, unit: s.unit, min: null, max: null })}>
                                    ＋ 入れる
                                </button>
                            </div>
                        ))}
                    </div>
                </section>
            )}

            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put(url);
                }}
            >
                <h2 className="mb-2 font-bold">点検の項目（{rows.length}個）</h2>
                <div className="space-y-3">
                    {rows.length === 0 && <p className="card p-6 text-center text-sm text-muted">上の提案から入れるか、下の「項目を追加」で作ってください</p>}
                    {rows.map((r, n) => (
                        <div key={r.id ?? `new-${n}`} className="card grid gap-3 p-4 sm:grid-cols-2">
                            <label>
                                <span className="label">項目</span>
                                <input className="input" required value={r.label} onChange={(e) => setRow(n, { label: e.target.value })} />
                            </label>
                            <label>
                                <span className="label">どこを見るか</span>
                                <input className="input" value={r.hint ?? ''} onChange={(e) => setRow(n, { hint: e.target.value })} />
                            </label>
                            <label>
                                <span className="label">答え方</span>
                                <select className="input" value={r.type} onChange={(e) => setRow(n, { type: e.target.value as Item['type'] })}>
                                    <option value="ok">異常なし・異常あり</option>
                                    <option value="number">数値を読む（おすすめ。見ないと書けない）</option>
                                </select>
                            </label>
                            {r.type === 'number' && (
                                <div className="grid grid-cols-3 gap-2">
                                    {(
                                        [
                                            ['unit', '単位'],
                                            ['min', '正常の下限'],
                                            ['max', '正常の上限'],
                                        ] as const
                                    ).map(([k, label]) => (
                                        <label key={k}>
                                            <span className="label">{label}</span>
                                            <input className="input" inputMode={k === 'unit' ? 'text' : 'decimal'} value={r[k] ?? ''} onChange={(e) => setRow(n, { [k]: e.target.value })} />
                                            {errors[`items.${n}.${k}`] && <span className="text-xs text-bad">数値で入れてください</span>}
                                        </label>
                                    ))}
                                </div>
                            )}
                            <div className="flex gap-3 text-sm sm:col-span-2">
                                {n > 0 && (
                                    <button type="button" className="text-accent-ink hover:underline" onClick={() => move(n)}>
                                        ↑ 上へ
                                    </button>
                                )}
                                <button type="button" className="text-bad hover:underline" onClick={() => form.setData('items', rows.filter((_, i) => i !== n))}>
                                    外す
                                </button>
                                {r.type === 'number' && !r.min && !r.max && <span className="text-muted">正常範囲が空のうちは記録だけします。普段の値が分かってから決めて構いません</span>}
                            </div>
                        </div>
                    ))}
                </div>
                {(errors.items || errors.interval_days) && <p className="mt-2 text-sm text-bad">{errors.items ?? errors.interval_days}</p>}
                <button type="button" className="btn mt-3" disabled={rows.length >= MAX} onClick={() => add({ label: '', hint: '', type: 'number', unit: '', min: null, max: null })}>
                    ＋ 項目を追加
                </button>

                <div className="mt-6 flex flex-wrap items-end gap-3">
                    <label>
                        <span className="label">点検の間隔</span>
                        <select className="input w-40" value={form.data.interval_days ?? 1} onChange={(e) => form.setData('interval_days', Number(e.target.value))}>
                            {[...new Set([1, 2, 3, 7, 14, 30, intervalDays ?? 1])].sort((a, b) => a - b).map((d) => (
                                <option key={d} value={d}>
                                    {d === 1 ? '毎日' : d === 7 ? '週に1回' : `${d}日ごと`}
                                </option>
                            ))}
                        </select>
                    </label>
                    <button className="btn btn-primary" disabled={form.processing || rows.length === 0}>
                        保存
                    </button>
                    <Link href="/checks" className="btn">
                        戻る
                    </Link>
                    {intervalDays && (
                        <Link
                            href={url}
                            method="put"
                            as="button"
                            data={{ interval_days: null, items: items as never }}
                            className="btn btn-danger ml-auto"
                            onBefore={() => window.confirm('この機械の日常点検をやめますか？（これまでの記録は残ります）')}
                        >
                            この機械の点検をやめる
                        </Link>
                    )}
                </div>
            </form>
        </AppLayout>
    );
}
