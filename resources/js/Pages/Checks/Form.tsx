import { Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { dateTime } from '@/lib/format';
import { shrinkPhoto } from '@/lib/image';
import type { Machine } from '@/types';
import type { Finding } from './Index';

type Item = { id: number; label: string; hint: string | null; type: 'ok' | 'number'; unit: string | null };
type Answer = { value: string; ok: boolean | null; comment: string };

export default function CheckForm({ machine, items, photoItemId, inspector, open }: { machine: Machine; items: Item[]; photoItemId: number | null; inspector: string; open: Finding[] }) {
    const form = useForm<{ inspector: string; photo: File | null; results: Record<number, Answer> }>({
        inspector,
        photo: null,
        results: Object.fromEntries(items.map((i) => [i.id, { value: '', ok: null, comment: '' }])),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const [preview, setPreview] = useState<string | null>(null);
    useEffect(() => {
        if (!form.data.photo) return;
        const url = URL.createObjectURL(form.data.photo);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [form.data.photo]);

    const set = (id: number, patch: Partial<Answer>) => form.setData('results', { ...form.data.results, [id]: { ...form.data.results[id], ...patch } });
    const answered = items.filter((i) => (i.type === 'number' ? form.data.results[i.id].value.trim() !== '' : form.data.results[i.id].ok !== null)).length;

    return (
        <AppLayout title="日常点検">
            <div className="mx-auto max-w-xl">
                <div className="mb-4">
                    <div className="text-lg font-bold">{machine.name}</div>
                    {machine.site && <div className="text-sm text-muted">{machine.site}</div>}
                </div>

                {items.length === 0 ? (
                    <p className="card p-6 text-center text-sm text-muted">この機械の点検項目はまだ設定されていません</p>
                ) : (
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.transform((d) => ({
                                ...d,
                                results: Object.fromEntries(Object.entries(d.results).map(([k, r]) => [k, { ...r, ok: r.ok === null ? '' : r.ok ? '1' : '0' }])),
                            }));
                            form.post(`/checks/${encodeURIComponent(machine.id)}`, { forceFormData: true });
                        }}
                    >
                        {open.length > 0 && (
                            <div className="mb-4 rounded-lg bg-warn-soft p-3 text-sm">
                                <p className="font-semibold text-warn">対応中の異常</p>
                                {open.map((f) => (
                                    <p key={f.id} className="text-ink-2">
                                        {f.label}：{f.comment ?? f.value}（{dateTime(f.at)}）
                                    </p>
                                ))}
                            </div>
                        )}

                        <ol className="space-y-3">
                            {items.map((i, n) => {
                                const r = form.data.results[i.id];
                                const error = errors[`results.${i.id}.value`] ?? errors[`results.${i.id}.ok`] ?? errors[`results.${i.id}.comment`];
                                return (
                                    <li key={i.id} className={`card p-4 ${error ? 'border-bad' : ''}`}>
                                        <div className="font-semibold">
                                            {n + 1}. {i.label}
                                        </div>
                                        {i.hint && <div className="text-sm text-muted">{i.hint}</div>}
                                        {i.type === 'number' ? (
                                            <label className="mt-3 flex items-center gap-2">
                                                <input
                                                    className="input h-12 w-36 text-lg tabular-nums"
                                                    inputMode="decimal"
                                                    aria-label={`${i.label}の値`}
                                                    placeholder="読んだ値"
                                                    value={r.value}
                                                    onChange={(e) => set(i.id, { value: e.target.value })}
                                                />
                                                <span>{i.unit}</span>
                                            </label>
                                        ) : (
                                            <div className="mt-3 grid grid-cols-2 gap-2" role="radiogroup" aria-label={i.label}>
                                                {([true, false] as const).map((ok) => (
                                                    <button
                                                        key={String(ok)}
                                                        type="button"
                                                        role="radio"
                                                        aria-checked={r.ok === ok}
                                                        className={`btn h-12 ${r.ok === ok ? (ok ? 'border-good bg-good-soft text-good' : 'border-bad bg-bad-soft text-bad') : ''}`}
                                                        onClick={() => set(i.id, { ok })}
                                                    >
                                                        {ok ? '異常なし' : '異常あり'}
                                                    </button>
                                                ))}
                                            </div>
                                        )}
                                        {(r.ok === false || r.comment !== '' || errors[`results.${i.id}.comment`]) && (
                                            <textarea
                                                className="input mt-2"
                                                rows={2}
                                                aria-label={`${i.label}の状況`}
                                                placeholder="どこがどうなっているか（例: 左側の配管の継ぎ目から油がにじんでいる）"
                                                value={r.comment}
                                                onChange={(e) => set(i.id, { comment: e.target.value })}
                                            />
                                        )}
                                        {i.id === photoItemId && (
                                            <div className="mt-3 rounded-lg bg-accent-soft p-3">
                                                <label className="block cursor-pointer text-sm font-semibold text-accent-ink">
                                                    📷 今日はここの写真を撮ってください（毎日変わります）
                                                    <input
                                                        type="file"
                                                        accept="image/*"
                                                        capture="environment"
                                                        className="mt-2 block w-full text-sm font-normal"
                                                        onChange={async (e) => {
                                                            const f = e.target.files?.[0];
                                                            if (f) form.setData('photo', await shrinkPhoto(f));
                                                        }}
                                                    />
                                                </label>
                                                {preview && <img src={preview} alt="撮った写真" className="mt-2 max-h-48 rounded-md" />}
                                                {errors.photo && <p className="mt-1 text-sm text-bad">{errors.photo}</p>}
                                            </div>
                                        )}
                                        {error && <p className="mt-2 text-sm text-bad">{error}</p>}
                                    </li>
                                );
                            })}
                        </ol>

                        <label className="mt-4 block">
                            <span className="label">点検した人</span>
                            <input className="input" required value={form.data.inspector} onChange={(e) => form.setData('inspector', e.target.value)} />
                        </label>
                        <button className="btn btn-primary mt-4 h-12 w-full text-base" disabled={form.processing || answered < items.length || !form.data.photo}>
                            {form.processing ? '送信中…' : `記録する（${answered}/${items.length}項目${form.data.photo ? '' : '・写真がまだです'}）`}
                        </button>
                    </form>
                )}
                <Link href={`/checks/${encodeURIComponent(machine.id)}/history`} className="mt-4 block text-center text-sm text-accent-ink hover:underline">
                    これまでの記録を見る
                </Link>
            </div>
        </AppLayout>
    );
}
