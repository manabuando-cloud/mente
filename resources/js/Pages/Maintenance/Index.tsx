import { Link, router, useForm, usePage } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';
import MachineSelect from '@/Components/MachineSelect';
import MaintenanceTabs from '@/Components/MaintenanceTabs';
import AppLayout from '@/Layouts/AppLayout';
import { yen } from '@/lib/format';
import type { Machine, SharedProps } from '@/types';

type PlanPart = { n: string; id: string | null; q: number | null; times: number; of: number };
type Plan = {
    id: number;
    machine_id: string;
    machine: string;
    site: string | null;
    title: string;
    kind: 'inspection' | 'custom';
    interval_months: number;
    note: string | null;
    last_done_on: string | null;
    last_case_id: string | null;
    last_case_pending: boolean;
    due_on: string | null;
    days_left: number | null;
    state: 'overdue' | 'soon' | 'ok' | 'unknown' | 'booked';
    arrangement: 'contract' | 'spot' | 'self' | null;
    contract_until: string | null;
    contract_ending: boolean;
    booked_on: string | null;
    booking_missed: boolean;
    parts: PlanPart[];
};
type Suggestion = {
    machine_id: string;
    machine: string;
    site: string | null;
    interval_months: number;
    inspections: number;
    last_done_on: string | null;
    due_on: string | null;
    overdue: boolean;
    recent_failures: number;
};
type FollowUp = {
    case_id: string;
    machine: string;
    site: string | null;
    date: string;
    symptom: string;
    kind: 'action' | 'watch';
    text: string;
    due_on: string | null;
    note: string | null;
    overdue: boolean;
    later_count: number;
    later_last: { id: string; date: string; symptom: string } | null;
};
type Hotspot = {
    machine_id: string;
    machine: string;
    site: string | null;
    count: number;
    previous: number;
    cost: number;
    repeats: { symptom: string; count: number; cases: { id: string; date: string }[] }[];
};
type Props = { schedule: Plan[]; suggestions: Suggestion[]; followUps: FollowUp[]; showOld: boolean; hotspots: Hotspot[]; machines: Machine[]; today: string };

const INTERVALS = [1, 2, 3, 6, 12, 24, 36];
const intervalLabel = (m: number) => (m % 12 === 0 ? `${m / 12}年ごと` : m === 6 ? '半年ごと' : `${m}か月ごと`);
const send = { preserveScroll: true };

export default function MaintenanceIndex({ schedule, suggestions, followUps, showOld, hotspots, machines, today }: Props) {
    const admin = !!usePage<SharedProps>().props.auth.user?.is_admin;
    const [adding, setAdding] = useState(false);
    const count = (s: Plan['state']) => schedule.filter((p) => p.state === s).length;

    return (
        <AppLayout
            title="予防保全"
            actions={
                admin && (
                    <button className="btn btn-primary" onClick={() => setAdding(!adding)}>
                        ＋ 定期作業を追加
                    </button>
                )
            }
        >
            <MaintenanceTabs />
            <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Tile label="期限切れ" value={count('overdue')} tone="bad" href="#schedule" />
                <Tile label="60日以内に期限" value={count('soon')} tone="warn" href="#schedule" />
                <Tile label="やり残し" value={followUps.length} tone="warn" href="#follow-ups" />
                <Tile label="予定が決まっていない機械" value={suggestions.length} href="#suggestions" />
            </div>

            {adding && <AddPlan machines={machines} today={today} onDone={() => setAdding(false)} />}
            {suggestions.length > 0 && <Suggestions items={suggestions} admin={admin} />}

            <Section id="schedule" title="点検・定期作業の予定" desc="点検は、対応履歴に点検の記録が入ると実施日と次の期限が自動で進みます。">
                {schedule.length === 0 ? (
                    <Empty>まだ予定がありません。{suggestions.length > 0 && '上の提案から登録できます'}</Empty>
                ) : (
                    <div className="card divide-y divide-line">
                        {schedule.map((p) => (
                            <PlanRow key={p.id} p={p} admin={admin} today={today} />
                        ))}
                    </div>
                )}
            </Section>

            <Section
                id="follow-ups"
                title="やり残し"
                desc="対応履歴の中の「交換を推奨」「部品を手配中」「様子見」などの記述と、「対応中」のままの履歴です。期日を決めるか、済んでいれば「済み」にしてください。"
                action={
                    <Link href={showOld ? '/maintenance' : '/maintenance?old=1'} preserveScroll className="text-sm text-accent-ink hover:underline">
                        {showOld ? '直近2年だけ表示' : '2年より前も表示'}
                    </Link>
                }
            >
                {followUps.length === 0 ? (
                    <Empty>やり残しはありません</Empty>
                ) : (
                    <div className="space-y-3">
                        {followUps.map((f) => (
                            <FollowUpCard key={f.case_id} f={f} today={today} />
                        ))}
                    </div>
                )}
            </Section>

            <Section title="故障が続いている機械" desc="直近1年に2回以上の対応があった機械です（点検と見積のみは除く。確認待ちの取込みは含みません）。">
                {hotspots.length === 0 ? (
                    <Empty>該当する機械はありません</Empty>
                ) : (
                    <div className="card divide-y divide-line">
                        {hotspots.map((h) => (
                            <div key={h.machine_id} className="p-4">
                                <div className="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                                    <Link href={`/cases?machine=${encodeURIComponent(h.machine_id)}`} className="font-semibold hover:text-accent-ink">
                                        {h.machine}
                                    </Link>
                                    {h.site && <span className="chip">{h.site}</span>}
                                    <span className="text-sm tabular-nums">
                                        直近1年 <b>{h.count}回</b>
                                        <span className="text-muted">（その前の1年 {h.previous}回）</span>
                                    </span>
                                    {h.cost > 0 && <span className="text-sm text-muted tabular-nums">費用 {yen(h.cost)}</span>}
                                </div>
                                {h.repeats.map((r) => (
                                    <p key={r.cases[0].id} className="mt-2 text-sm text-ink-2">
                                        <span className="font-medium text-warn">似た症状が{r.count}回</span> {r.symptom}{' '}
                                        {r.cases.map((c) => (
                                            <Link key={c.id} href={`/cases/${c.id}`} className="mr-2 text-accent-ink tabular-nums hover:underline">
                                                {c.date}
                                            </Link>
                                        ))}
                                    </p>
                                ))}
                            </div>
                        ))}
                    </div>
                )}
            </Section>
        </AppLayout>
    );
}

function Suggestions({ items, admin }: { items: Suggestion[]; admin: boolean }) {
    const [interval, setIntervalOf] = useState<Record<string, number>>({});
    const [excluded, setExcluded] = useState<string[]>([]);
    const withInterval = (s: Suggestion) => ({ machine_id: s.machine_id, interval_months: interval[s.machine_id] ?? s.interval_months });
    const chosen = items.filter((s) => !excluded.includes(s.machine_id));
    const adopt = (list: Suggestion[], active: boolean) => router.post('/maintenance/plans/adopt', { items: list.map(withInterval), active }, send);

    return (
        <Section
            id="suggestions"
            title="点検予定の提案"
            desc="過去の点検の間隔から出した案です。直近2年に記録がある機械だけを挙げています。最近の点検の報告書がまだ取り込まれていないと、実施済みでも「期限切れ」と出ます。"
            action={
                admin && (
                    <button className="btn btn-primary" disabled={chosen.length === 0} onClick={() => adopt(chosen, true)}>
                        選んだ{chosen.length}台を登録
                    </button>
                )
            }
        >
            <div className="card divide-y divide-line">
                {items.map((s) => (
                    <div key={s.machine_id} className="flex flex-wrap items-center gap-x-4 gap-y-2 p-3 text-sm">
                        {admin && (
                            <input
                                type="checkbox"
                                className="size-4"
                                aria-label={`${s.machine} を登録する`}
                                checked={!excluded.includes(s.machine_id)}
                                onChange={() => setExcluded((e) => (e.includes(s.machine_id) ? e.filter((x) => x !== s.machine_id) : [...e, s.machine_id]))}
                            />
                        )}
                        <div className="min-w-56 flex-1">
                            <span className="font-semibold">{s.machine}</span> {s.site && <span className="chip">{s.site}</span>}
                            <div className="text-xs text-muted tabular-nums">
                                {s.inspections > 0 ? `点検の記録 ${s.inspections}回・前回 ${s.last_done_on}` : '点検の記録なし'} ／ 直近2年の故障 {s.recent_failures}回
                            </div>
                        </div>
                        <span className={`tabular-nums ${s.overdue ? 'font-medium text-bad' : 'text-ink-2'}`}>
                            {s.due_on ? `次回 ${s.due_on}${s.overdue ? '（超過）' : ''}` : '前回の実施日が不明'}
                        </span>
                        {admin && (
                            <>
                                <IntervalSelect value={withInterval(s).interval_months} onChange={(m) => setIntervalOf((v) => ({ ...v, [s.machine_id]: m }))} />
                                <button className="text-xs text-muted hover:underline" onClick={() => adopt([s], false)}>
                                    予定しない
                                </button>
                            </>
                        )}
                    </div>
                ))}
            </div>
        </Section>
    );
}

const STATE = {
    overdue: { label: '期限切れ', cls: 'bg-bad-soft text-bad' },
    soon: { label: 'もうすぐ', cls: 'bg-warn-soft text-warn' },
    ok: { label: '予定どおり', cls: 'bg-good-soft text-good' },
    unknown: { label: '実施日が不明', cls: '' },
    booked: { label: '日程決定', cls: 'bg-accent-soft text-accent-ink' },
};
const ARRANGEMENT = { contract: '保守契約', spot: '都度依頼', self: '社内で実施' };

function PlanRow({ p, admin, today }: { p: Plan; admin: boolean; today: string }) {
    const [mode, setMode] = useState<'done' | 'edit' | 'book' | null>(null);
    const [bookOn, setBookOn] = useState(p.booked_on ?? '');
    const [doneOn, setDoneOn] = useState(today);
    const edit = useForm({ title: p.title, interval_months: p.interval_months, note: p.note ?? '', arrangement: p.arrangement ?? '', contract_until: p.contract_until ?? '' });
    const close = { ...send, onSuccess: () => setMode(null) };

    return (
        <div className="p-4 text-sm">
            <div className="flex flex-wrap items-start gap-x-4 gap-y-2">
                <div className="min-w-56 flex-1">
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span className={`chip ${STATE[p.state].cls}`}>{STATE[p.state].label}</span>
                        <Link href={`/?machine=${encodeURIComponent(p.machine_id)}`} className="font-semibold hover:text-accent-ink">
                            {p.machine}
                        </Link>
                        {p.site && <span className="chip">{p.site}</span>}
                        {p.arrangement && <span className="chip">{ARRANGEMENT[p.arrangement]}</span>}
                    </div>
                    <div className="mt-1 text-ink-2">
                        {p.title}（{intervalLabel(p.interval_months)}）
                        {p.last_done_on && (
                            <span className="text-muted tabular-nums">
                                {' '}
                                前回{' '}
                                {p.last_case_id ? (
                                    <Link href={`/cases/${p.last_case_id}`} className="text-accent-ink hover:underline">
                                        {p.last_done_on}
                                    </Link>
                                ) : (
                                    p.last_done_on
                                )}
                                {p.last_case_pending && '（確認待ちの報告書）'}
                            </span>
                        )}
                    </div>
                    {p.booked_on && (
                        <div className={`mt-1 tabular-nums ${p.booking_missed ? 'text-bad' : 'text-accent-ink'}`}>
                            実施予定日 {p.booked_on}
                            {p.booking_missed && '（過ぎましたが、点検の記録がありません）'}
                        </div>
                    )}
                    {p.arrangement === 'spot' && !p.booked_on && (p.state === 'overdue' || p.state === 'soon') && <div className="mt-1 text-warn">業者への依頼が必要です</div>}
                    {p.contract_until && <div className={`mt-1 tabular-nums ${p.contract_ending ? 'text-warn' : 'text-muted'}`}>保守契約 {p.contract_until} まで{p.contract_ending && '（更新を確認してください）'}</div>}
                    {p.note && <div className="mt-1 whitespace-pre-wrap text-muted">{p.note}</div>}
                </div>
                <div className="text-right tabular-nums">
                    {p.due_on && (
                        <>
                            <div className="font-semibold">{p.due_on}</div>
                            <div className={`text-xs ${p.state === 'overdue' ? 'text-bad' : 'text-muted'}`}>{p.days_left! < 0 ? `${-p.days_left!}日超過` : `あと${p.days_left}日`}</div>
                        </>
                    )}
                </div>
                <div className="flex gap-2">
                    <button className="btn px-3 py-1.5" aria-expanded={mode === 'book'} onClick={() => setMode(mode === 'book' ? null : 'book')}>
                        日程
                    </button>
                    <button className="btn px-3 py-1.5" aria-expanded={mode === 'done'} onClick={() => setMode(mode === 'done' ? null : 'done')}>
                        実施した
                    </button>
                    {admin && (
                        <button className="btn px-3 py-1.5" aria-expanded={mode === 'edit'} onClick={() => setMode(mode === 'edit' ? null : 'edit')}>
                            変更
                        </button>
                    )}
                </div>
            </div>
            {p.parts.length > 0 && (
                <details className="mt-2">
                    <summary className="cursor-pointer text-accent-ink">点検でよく使う部品（{p.parts.length}点）</summary>
                    <ul className="mt-1 space-y-0.5 pl-4 text-ink-2">
                        {p.parts.map((x) => (
                            <li key={x.id ?? x.n}>
                                {x.n}
                                {x.id && <span className="ml-2 font-mono text-xs">{x.id}</span>}
                                {x.q != null && <span className="ml-1">×{x.q}</span>}
                                <span className="ml-2 text-xs text-muted">{x.of === 1 ? '前回使用' : `直近${x.of}回のうち${x.times}回`}</span>
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            {mode === 'book' && (
                <div className="mt-3 flex flex-wrap items-center gap-2 rounded-lg bg-surface-2 p-3">
                    <input type="date" className="input w-44" aria-label="実施の予定日" min={today} value={bookOn} onChange={(e) => setBookOn(e.target.value)} />
                    <button className="btn btn-primary" disabled={!bookOn} onClick={() => router.post(`/maintenance/plans/${p.id}/book`, { booked_on: bookOn }, close)}>
                        この日に決まった
                    </button>
                    {p.booked_on && (
                        <button className="btn" onClick={() => router.post(`/maintenance/plans/${p.id}/book`, { booked_on: null }, close)}>
                            予定日を取り消す
                        </button>
                    )}
                    <span className="text-xs text-muted">日程が決まっている間は、期限切れとして知らせません</span>
                </div>
            )}
            {mode === 'done' && (
                <div className="mt-3 flex flex-wrap items-center gap-2 rounded-lg bg-surface-2 p-3">
                    <input type="date" className="input w-44" aria-label="実施した日" value={doneOn} max={today} onChange={(e) => setDoneOn(e.target.value)} />
                    <button className="btn btn-primary" disabled={!doneOn} onClick={() => router.post(`/maintenance/plans/${p.id}/done`, { done_on: doneOn }, close)}>
                        実施日だけ記録
                    </button>
                    <Link href={`/cases/create?machine=${encodeURIComponent(p.machine_id)}&symptom=${encodeURIComponent(p.title)}`} className="btn">
                        内容も対応履歴に登録する
                    </Link>
                </div>
            )}
            {mode === 'edit' && (
                <form
                    className="mt-3 flex flex-wrap items-center gap-2 rounded-lg bg-surface-2 p-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        edit.put(`/maintenance/plans/${p.id}`, close);
                    }}
                >
                    <input className="input w-48" aria-label="作業名" required value={edit.data.title} onChange={(e) => edit.setData('title', e.target.value)} />
                    <IntervalSelect value={edit.data.interval_months} onChange={(m) => edit.setData('interval_months', m)} />
                    <select
                        className="input w-36"
                        aria-label="手配の方法"
                        value={edit.data.arrangement}
                        onChange={(e) => edit.setData('arrangement', e.target.value as typeof edit.data.arrangement)}
                    >
                        <option value="">手配: 未設定</option>
                        {Object.entries(ARRANGEMENT).map(([k, label]) => (
                            <option key={k} value={k}>
                                {label}
                            </option>
                        ))}
                    </select>
                    {edit.data.arrangement === 'contract' && (
                        <label className="flex items-center gap-2 text-xs text-muted">
                            契約の満了日
                            <input type="date" className="input w-44" value={edit.data.contract_until} onChange={(e) => edit.setData('contract_until', e.target.value)} />
                        </label>
                    )}
                    <input className="input min-w-48 flex-1" placeholder="メモ（業者・注意点など）" value={edit.data.note} onChange={(e) => edit.setData('note', e.target.value)} />
                    <button className="btn btn-primary" disabled={edit.processing}>
                        保存
                    </button>
                    <button
                        type="button"
                        className="btn btn-danger"
                        onClick={() => window.confirm(`「${p.machine} ${p.title}」の予定をやめますか？`) && router.delete(`/maintenance/plans/${p.id}`, send)}
                    >
                        予定をやめる
                    </button>
                </form>
            )}
        </div>
    );
}

function FollowUpCard({ f, today }: { f: FollowUp; today: string }) {
    const [due, setDue] = useState(f.due_on ?? '');
    const save = (data: { status: 'planned' | 'done' | 'dismissed'; due_on?: string }) => router.put(`/maintenance/follow-ups/${f.case_id}`, data, send);

    return (
        <article className="card p-4 text-sm">
            <header className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span className={`chip ${f.kind === 'action' ? 'bg-warn-soft text-warn' : ''}`}>{f.kind === 'action' ? '要対応' : '様子見'}</span>
                {f.due_on && <span className={`chip ${f.overdue ? 'bg-bad-soft text-bad' : 'bg-accent-soft text-accent-ink'}`}>期日 {f.due_on}{f.overdue && '（超過）'}</span>}
                <span className="font-semibold">{f.machine}</span>
                {f.site && <span className="chip">{f.site}</span>}
                <span className="text-muted tabular-nums">{f.date}</span>
            </header>
            <p className="mt-2 font-medium">{f.text}</p>
            <Link href={`/cases/${f.case_id}`} className="mt-1 line-clamp-2 text-ink-2 hover:text-accent-ink">
                元の症状: {f.symptom}
            </Link>
            {f.later_last && (
                <p className="mt-1 text-xs text-muted">
                    この後、同じ機械で{f.later_count}件の記録があります。済んでいないか確認してください（最新{' '}
                    <Link href={`/cases/${f.later_last.id}`} className="text-accent-ink hover:underline">
                        {f.later_last.date}
                    </Link>
                    ）
                </p>
            )}
            <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-line pt-3">
                <input type="date" className="input w-44" aria-label="対応する期日" min={today} value={due} onChange={(e) => setDue(e.target.value)} />
                <button className="btn" disabled={!due || due === f.due_on} onClick={() => save({ status: 'planned', due_on: due })}>
                    期日を決める
                </button>
                <span className="ml-auto flex gap-2">
                    <button className="btn" onClick={() => save({ status: 'dismissed' })}>
                        対応不要
                    </button>
                    <button className="btn btn-primary" onClick={() => save({ status: 'done' })}>
                        ✓ 済み
                    </button>
                </span>
            </div>
        </article>
    );
}

function AddPlan({ machines, today, onDone }: { machines: Machine[]; today: string; onDone: () => void }) {
    const form = useForm({ machine_id: '', title: '', kind: 'custom' as 'custom' | 'inspection', interval_months: 3, last_done_on: '', note: '' });

    return (
        <form
            className="card mb-6 grid gap-3 p-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/maintenance/plans', { ...send, onSuccess: onDone });
            }}
        >
            <div className="sm:col-span-2">
                <span className="label">機種</span>
                <MachineSelect machines={machines} value={form.data.machine_id} onChange={(v) => form.setData('machine_id', v)} />
                {form.errors.machine_id && <p className="mt-1 text-xs text-bad">{form.errors.machine_id}</p>}
            </div>
            <label>
                <span className="label">種類</span>
                <select
                    className="input"
                    value={form.data.kind}
                    onChange={(e) => {
                        const kind = e.target.value as 'custom' | 'inspection';
                        form.setData({ ...form.data, kind, title: kind === 'inspection' ? '定期点検' : '', interval_months: kind === 'inspection' ? 12 : 3 });
                    }}
                >
                    <option value="custom">清掃・給油・部品交換など</option>
                    <option value="inspection">定期点検（履歴から実施日を自動で更新）</option>
                </select>
            </label>
            <label>
                <span className="label">作業名</span>
                <input className="input" required placeholder="例: チラーの水とフィルターの交換" value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} />
            </label>
            <div>
                <span className="label">間隔</span>
                <IntervalSelect value={form.data.interval_months} onChange={(m) => form.setData('interval_months', m)} />
            </div>
            <label>
                <span className="label">前回の実施日（分かれば）</span>
                <input type="date" className="input" max={today} value={form.data.last_done_on} onChange={(e) => form.setData('last_done_on', e.target.value)} />
            </label>
            <label className="sm:col-span-2">
                <span className="label">メモ（任意）</span>
                <input className="input" value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
            </label>
            <div className="flex gap-2 sm:col-span-2">
                <button className="btn btn-primary" disabled={form.processing || !form.data.machine_id}>
                    追加
                </button>
                <button type="button" className="btn" onClick={onDone}>
                    やめる
                </button>
            </div>
        </form>
    );
}

function IntervalSelect({ value, onChange }: { value: number; onChange: (m: number) => void }) {
    return (
        <select className="input w-32" aria-label="間隔" value={value} onChange={(e) => onChange(Number(e.target.value))}>
            {[...new Set([...INTERVALS, value])].sort((a, b) => a - b).map((m) => (
                <option key={m} value={m}>
                    {intervalLabel(m)}
                </option>
            ))}
        </select>
    );
}

function Tile({ label, value, tone, href }: { label: string; value: number; tone?: 'bad' | 'warn'; href: string }) {
    return (
        <a href={href} className="card p-4 hover:bg-surface-2">
            <div className="text-xs text-muted">{label}</div>
            <div className={`mt-1 text-2xl font-bold tabular-nums ${value > 0 && tone ? { bad: 'text-bad', warn: 'text-warn' }[tone] : ''}`}>{value}件</div>
        </a>
    );
}

function Section({ id, title, desc, action, children }: { id?: string; title: string; desc: string; action?: ReactNode; children: ReactNode }) {
    return (
        <section id={id} className="mb-8 scroll-mt-20">
            <div className="mb-2 flex flex-wrap items-end justify-between gap-2">
                <div className="min-w-0 flex-1 basis-80">
                    <h2 className="font-bold">{title}</h2>
                    <p className="text-xs text-muted">{desc}</p>
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

function Empty({ children }: { children: ReactNode }) {
    return <p className="card p-6 text-center text-sm text-muted">{children}</p>;
}
