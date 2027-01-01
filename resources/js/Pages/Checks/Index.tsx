import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import MachineSelect from '@/Components/MachineSelect';
import MaintenanceTabs from '@/Components/MaintenanceTabs';
import AppLayout from '@/Layouts/AppLayout';
import { dateTime } from '@/lib/format';
import type { Machine, SharedProps } from '@/types';

type Row = {
    machine_id: string;
    machine: string;
    site: string | null;
    interval_days: number;
    last_at: string | null;
    inspector: string | null;
    days: number | null;
    last_ng: number;
    month_count: number;
    state: 'stopped' | 'never' | 'due' | 'done';
};
export type Finding = {
    id: number;
    machine_id: string;
    machine: string;
    site: string | null;
    label: string;
    value: string;
    range: string | null;
    comment: string | null;
    inspector: string;
    at: string;
    photo_url?: string | null;
};

const STATE = {
    stopped: { label: '止まっています', cls: 'bg-bad-soft text-bad' },
    never: { label: 'まだ0回', cls: 'bg-warn-soft text-warn' },
    due: { label: '点検する', cls: 'bg-warn-soft text-warn' },
    done: { label: '実施済み', cls: 'bg-good-soft text-good' },
};
const path = (id: string) => `/checks/${encodeURIComponent(id)}`;

export default function ChecksIndex({ machines, findings, machineOptions }: { machines: Row[]; findings: Finding[]; machineOptions: Machine[] }) {
    const admin = !!usePage<SharedProps>().props.auth.user?.is_admin;

    return (
        <AppLayout
            title="日常点検"
            actions={
                machines.length > 0 && (
                    <>
                        <Link href="/checks/board" className="btn">
                            掲示用の画面
                        </Link>
                        {admin && (
                            <Link href="/checks/qr" className="btn">
                                QRコードを印刷
                            </Link>
                        )}
                    </>
                )
            }
        >
            <MaintenanceTabs />

            {findings.length > 0 && (
                <section className="mb-8">
                    <h2 className="mb-2 font-bold">未処理の異常（{findings.length}件）</h2>
                    <div className="space-y-3">
                        {findings.map((f) => (
                            <FindingCard key={f.id} f={f} />
                        ))}
                    </div>
                </section>
            )}

            <section className="mb-8">
                <h2 className="mb-2 font-bold">対象の機械</h2>
                {machines.length === 0 ? (
                    <p className="card p-6 text-center text-sm text-muted">
                        まだ対象の機械がありません。{admin ? '下で機械を選んで項目を決めてください。故障の多い2〜3台から始めるのがおすすめです。' : '管理者が設定すると、ここに表示されます。'}
                    </p>
                ) : (
                    <div className="card divide-y divide-line">
                        {machines.map((m) => (
                            <div key={m.machine_id} className="flex flex-wrap items-center gap-x-4 gap-y-2 p-4 text-sm">
                                <div className="min-w-56 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className={`chip ${STATE[m.state].cls}`}>{STATE[m.state].label}</span>
                                        <span className="font-semibold">{m.machine}</span>
                                        {m.site && <span className="chip">{m.site}</span>}
                                    </div>
                                    <div className="mt-1 text-xs text-muted tabular-nums">
                                        {m.interval_days === 1 ? '毎日' : `${m.interval_days}日ごと`}
                                        {m.last_at && ` ／ 最後 ${dateTime(m.last_at)} ${m.inspector}`}
                                        {` ／ 直近30日 ${m.month_count}回`}
                                    </div>
                                </div>
                                <div className="flex gap-2">
                                    <Link href={path(m.machine_id)} className={`btn ${m.state === 'done' ? '' : 'btn-primary'}`}>
                                        点検する
                                    </Link>
                                    <Link href={`${path(m.machine_id)}/history`} className="btn">
                                        記録
                                    </Link>
                                    {admin && (
                                        <Link href={`${path(m.machine_id)}/setup`} className="btn">
                                            設定
                                        </Link>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </section>

            {admin && (
                <section className="card p-4">
                    <h2 className="mb-2 text-sm font-bold">機械を追加する</h2>
                    <MachineSelect machines={machineOptions} value="" onChange={(id) => id && router.get(`${path(id)}/setup`)} />
                </section>
            )}
        </AppLayout>
    );
}

function FindingCard({ f }: { f: Finding }) {
    const [text, setText] = useState('');
    const symptom = `${f.label}：${f.comment ?? f.value}（日常点検で発見）`;

    return (
        <article className="card p-4 text-sm">
            <header className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span className="chip bg-bad-soft text-bad">異常</span>
                <Link href={`${path(f.machine_id)}/history`} className="font-semibold hover:text-accent-ink">
                    {f.machine}
                </Link>
                {f.site && <span className="chip">{f.site}</span>}
                <span className="text-muted tabular-nums">
                    {dateTime(f.at)} {f.inspector}
                </span>
            </header>
            <p className="mt-2 font-medium">
                {f.label}：{f.value}
                {f.range && <span className="font-normal text-muted">（正常 {f.range}）</span>}
            </p>
            {f.comment && <p className="whitespace-pre-wrap text-ink-2">{f.comment}</p>}
            {f.photo_url && (
                <a href={f.photo_url} target="_blank" rel="noreferrer">
                    <img src={f.photo_url} alt={`${f.label}の写真`} className="mt-2 h-32 rounded-md border border-line object-cover" loading="lazy" />
                </a>
            )}
            <form
                className="mt-3 flex flex-wrap items-center gap-2 border-t border-line pt-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    router.put(`/check-results/${f.id}/resolve`, { resolution: text }, { preserveScroll: true });
                }}
            >
                <input className="input min-w-48 flex-1" required placeholder="対応した内容（点検した人にも見えます）" value={text} onChange={(e) => setText(e.target.value)} />
                <button className="btn btn-primary">処理済みにする</button>
                <Link href={`/cases/create?machine=${encodeURIComponent(f.machine_id)}&symptom=${encodeURIComponent(symptom)}`} className="btn">
                    対応履歴に登録
                </Link>
            </form>
        </article>
    );
}
