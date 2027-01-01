import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import type { Case } from '@/types';

type SameDayCase = { id: string; symptom: string; action: string | null; report_url: string | null };
type ReviewCase = Case & { same_day: SameDayCase[] };
type Filters = { machine: string; dup: '' | 'only' | 'none' };
type Props = {
    status: 'pending' | 'rejected';
    filters: Filters;
    cases: { data: ReviewCase[]; total: number; current_page: number; last_page: number; prev_url: string | null; next_url: string | null };
    counts: Record<string, number>;
    dupCount: number;
    machines: { id: string; name: string; count: number }[];
};

export default function ReviewIndex({ status, filters, cases, counts, dupCount, machines }: Props) {
    const [selected, setSelected] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);

    // 処理済み・別ページのものが選択に残らないよう、表示中のものだけを数える
    const ids = cases.data.map((c) => c.id).filter((id) => selected.includes(id));
    // 重複の可能性があるものは「すべて選択」に含めない（1件ずつ見て決めてもらう）
    const selectable = cases.data.filter((c) => c.same_day.length === 0).map((c) => c.id);
    const allSelected = selectable.length > 0 && selectable.every((id) => selected.includes(id));

    const filter = (patch: Partial<Filters>) => {
        const next = { ...filters, ...patch };
        setSelected([]);
        router.get('/review', { status, ...(next.machine && { machine: next.machine }), ...(next.dup && { dup: next.dup }) }, { preserveState: true });
    };
    const bulk = (decision: 'approve' | 'reject') => {
        if (!window.confirm(`選択した${ids.length}件を${decision === 'approve' ? '承認' : '却下'}します。よろしいですか？`)) return;
        router.post('/review/bulk', { decision, ids }, {
            onStart: () => setBusy(true),
            onSuccess: () => setSelected([]),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <AppLayout title="取込レビュー">
            <p className="mb-4 text-sm text-ink-2">
                Driveの作業報告書PDFからAIが自動抽出した対応履歴です。内容を確認し、必要なら修正してから承認してください。承認すると正式な対応履歴になり、Slackに通知されます（まとめて承認したときは1通だけ）。
            </p>
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <div className="flex gap-1">
                    {(
                        [
                            ['pending', '確認待ち'],
                            ['rejected', '却下済み'],
                        ] as const
                    ).map(([key, label]) => (
                        <Link
                            key={key}
                            href={`/review?status=${key}`}
                            className={`rounded-md px-3 py-1.5 text-sm font-medium ${status === key ? 'bg-accent-soft text-accent-ink' : 'text-ink-2 hover:bg-surface-2'}`}
                        >
                            {label} <span className="tabular-nums">{counts[key] ?? 0}</span>
                        </Link>
                    ))}
                </div>
                <div className="flex w-full flex-col gap-2 sm:ml-auto sm:w-auto sm:flex-row">
                    <select className="input sm:w-72" aria-label="機種で絞り込む" value={filters.machine} onChange={(e) => filter({ machine: e.target.value })}>
                        <option value="">すべての機種</option>
                        {machines.map((m) => (
                            <option key={m.id} value={m.id}>
                                {m.name}（{m.count}件）
                            </option>
                        ))}
                    </select>
                    <select className="input sm:w-60" aria-label="重複の可能性で絞り込む" value={filters.dup} onChange={(e) => filter({ dup: e.target.value as Filters['dup'] })}>
                        <option value="">重複の可能性: すべて</option>
                        <option value="none">重複なしだけ</option>
                        <option value="only">重複の可能性あり（{dupCount}件）</option>
                    </select>
                </div>
            </div>

            {status === 'pending' && cases.data.length > 0 && (
                <div className="card sticky top-16 z-10 mb-3 flex flex-wrap items-center gap-x-3 gap-y-2 p-3 shadow-sm">
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            className="size-4"
                            checked={allSelected}
                            disabled={selectable.length === 0}
                            onChange={() => setSelected(allSelected ? [] : selectable)}
                        />
                        このページの重複なしをすべて選択（{selectable.length}件）
                    </label>
                    <div className="ml-auto flex items-center gap-2">
                        <span className="text-sm text-muted tabular-nums">{ids.length}件選択中</span>
                        <button className="btn btn-danger" disabled={busy || ids.length === 0} onClick={() => bulk('reject')}>
                            却下
                        </button>
                        <button className="btn btn-primary" disabled={busy || ids.length === 0} onClick={() => bulk('approve')}>
                            ✓ まとめて承認
                        </button>
                    </div>
                </div>
            )}

            <div className="space-y-3">
                {cases.data.length === 0 && <p className="card p-8 text-center text-sm text-muted">対象の対応履歴はありません</p>}
                {cases.data.map((c) => (
                    <ReviewItem
                        key={c.id}
                        c={c}
                        selected={selected.includes(c.id)}
                        onSelect={() => setSelected((s) => (s.includes(c.id) ? s.filter((id) => id !== c.id) : [...s, c.id]))}
                    />
                ))}
            </div>

            {cases.last_page > 1 && (
                <nav className="mt-5 flex items-center justify-center gap-3 text-sm">
                    {cases.prev_url ? (
                        <Link href={cases.prev_url} className="btn">
                            ← 前へ
                        </Link>
                    ) : (
                        <span className="btn opacity-40">← 前へ</span>
                    )}
                    <span className="text-muted tabular-nums">
                        {cases.current_page} / {cases.last_page}（全{cases.total}件）
                    </span>
                    {cases.next_url ? (
                        <Link href={cases.next_url} className="btn">
                            次へ →
                        </Link>
                    ) : (
                        <span className="btn opacity-40">次へ →</span>
                    )}
                </nav>
            )}
        </AppLayout>
    );
}

function ReviewItem({ c, selected, onSelect }: { c: ReviewCase; selected: boolean; onSelect: () => void }) {
    const [note, setNote] = useState(c.review_note ?? '');
    const pending = c.review_status === 'pending';
    const post = (data: { decision: 'approve' | 'reject' | 'reopen' | 'merge'; review_note?: string; merge_into?: string }) =>
        router.post(`/review/${c.id}`, data, { preserveScroll: true });
    const decide = (decision: 'approve' | 'reject' | 'reopen') => post({ decision, review_note: note });

    return (
        <article className={`card p-4 ${selected ? 'border-accent' : ''}`}>
            <header className="mb-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
                {pending && <input type="checkbox" className="size-4" aria-label={`${c.symptom} を選択`} checked={selected} onChange={onSelect} />}
                <span className="font-semibold text-ink-2 tabular-nums">{c.date ?? '日付不明'}</span>
                <span>
                    <span className="font-semibold text-ink">{c.machine?.model ?? c.machine_id}</span> {c.machine_id}
                </span>
                {c.source_url && (
                    <a href={c.source_url} target="_blank" rel="noreferrer" className="font-medium text-accent-ink hover:underline">
                        📄 元のPDFを開く
                    </a>
                )}
            </header>
            <h3 className="font-semibold">{c.symptom}</h3>
            <dl className="mt-2 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                <Item label="原因" value={c.cause} />
                <Item label="対処" value={c.action} />
                <Item label="エラーコード" value={c.codes_raw} />
                <Item label="交換部品" value={c.parts.map((p) => `${p.n}${p.id ? `（${p.id}）` : ''}${p.q != null ? ` ×${p.q}` : ''}`).join('\n') || null} />
                <Item label="担当者" value={c.engineer} />
                <Item label="報告書番号" value={c.report_no} />
            </dl>
            {pending && c.same_day.length > 0 && (
                <section className="mt-3 rounded-lg bg-warn-soft p-3 text-sm">
                    <p className="text-xs font-semibold text-warn">⚠ 同じ機械・同じ日の履歴がすでにあります。同じ内容なら「まとめる」を押すと、報告書のリンクだけ既存の履歴に移します</p>
                    <ul className="mt-2 space-y-2">
                        {c.same_day.map((e) => (
                            <li key={e.id} className="flex flex-wrap items-start gap-2">
                                <div className="min-w-0 flex-1">
                                    <a href={`/cases/${e.id}`} target="_blank" rel="noreferrer" className="font-medium text-ink hover:underline">
                                        {e.symptom}
                                    </a>
                                    {e.action && <p className="text-xs text-ink-2">対処: {e.action}</p>}
                                    {e.report_url && <p className="text-xs text-muted">報告書リンクあり</p>}
                                </div>
                                <button className="btn" onClick={() => post({ decision: 'merge', merge_into: e.id })}>
                                    まとめる
                                </button>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-line pt-3">
                <input className="input min-w-48 flex-1" placeholder="レビューメモ（任意）" value={note} onChange={(e) => setNote(e.target.value)} />
                <Link href={`/cases/${c.id}/edit`} className="btn">
                    ✎ 修正
                </Link>
                {pending ? (
                    <>
                        <button className="btn btn-danger" onClick={() => decide('reject')}>
                            却下
                        </button>
                        <button className="btn btn-primary" onClick={() => decide('approve')}>
                            ✓ 承認
                        </button>
                    </>
                ) : (
                    <button className="btn" onClick={() => decide('reopen')}>
                        確認待ちに戻す
                    </button>
                )}
            </div>
        </article>
    );
}

function Item({ label, value }: { label: string; value: string | null }) {
    return (
        <div>
            <dt className="text-xs font-semibold text-muted">{label}</dt>
            <dd className={`whitespace-pre-wrap ${value ? 'text-ink-2' : 'text-muted'}`}>{value || '（空）'}</dd>
        </div>
    );
}
