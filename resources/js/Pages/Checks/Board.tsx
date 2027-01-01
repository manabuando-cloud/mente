import { Head, Link, usePoll } from '@inertiajs/react';
import { dateTime } from '@/lib/format';
import type { Finding } from './Index';

type Day = { date: string; label: string; weekday: string; weekend: boolean };
type Row = { machine_id: string; machine: string; site: string | null; state: 'stopped' | 'never' | 'due' | 'done'; cells: ({ ng: number; inspector: string } | null)[] };
type Props = { days: Day[]; machines: Row[]; findings: Finding[]; openCount: number; resolved: (Finding & { resolution: string | null })[] };

/** 現場のモニター・タブレットに出しておく画面。離れて読めるよう文字を大きくし、1分ごとに自動で更新する */
export default function CheckBoard({ days, machines, findings, openCount, resolved }: Props) {
    usePoll(60_000);
    const left = machines.filter((m) => m.state !== 'done').length;

    return (
        <div className="min-h-screen p-4 lg:p-6">
            <Head title="日常点検 掲示板" />
            <header className="mb-4 flex flex-wrap items-baseline gap-x-6 gap-y-1">
                <h1 className="text-2xl font-bold lg:text-3xl">日常点検</h1>
                <p className={`text-xl font-bold lg:text-2xl ${left ? 'text-warn' : 'text-good'}`}>{left ? `まだの機械 ${left}台` : '✓ すべて済んでいます'}</p>
                {openCount > 0 && <p className="text-xl font-bold text-bad lg:text-2xl">対応待ちの異常 {openCount}件</p>}
                <Link href="/checks" className="ml-auto text-sm text-muted hover:underline">
                    通常の画面へ
                </Link>
            </header>

            <div className="card overflow-x-auto">
                <table className="w-full border-collapse text-center">
                    <thead>
                        <tr className="text-sm text-muted">
                            <th className="sticky left-0 bg-surface p-3 text-left font-medium">機械</th>
                            {days.map((d, i) => (
                                <th key={d.date} className={`min-w-14 p-2 font-medium ${i === days.length - 1 ? 'bg-accent-soft text-accent-ink' : d.weekend ? 'bg-surface-2' : ''}`}>
                                    <div className="tabular-nums">{i === days.length - 1 ? '今日' : d.label}</div>
                                    <div className="text-xs">{d.weekday}</div>
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {machines.map((m) => (
                            <tr key={m.machine_id} className="border-t border-line">
                                <th className="sticky left-0 bg-surface p-3 text-left text-base font-semibold lg:text-lg">
                                    {m.machine}
                                    {m.site && <span className="ml-2 text-xs font-normal text-muted">{m.site}</span>}
                                </th>
                                {m.cells.map((c, i) => (
                                    <td key={days[i].date} className={`p-2 ${i === days.length - 1 ? 'bg-accent-soft' : days[i].weekend ? 'bg-surface-2' : ''}`}>
                                        {c ? (
                                            <>
                                                <div className={`text-xl font-bold ${c.ng ? 'text-bad' : 'text-good'}`} aria-label={c.ng ? `異常${c.ng}件` : '異常なし'}>
                                                    {c.ng ? `⚠${c.ng}` : '✓'}
                                                </div>
                                                <div className="mx-auto max-w-16 truncate text-xs text-muted">{c.inspector}</div>
                                            </>
                                        ) : (
                                            i === days.length - 1 && m.state !== 'done' && <span className="text-sm font-bold text-warn">まだ</span>
                                        )}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
                {machines.length === 0 && <p className="p-8 text-center text-muted">日常点検の対象の機械がまだありません</p>}
            </div>

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                <section className="card p-4">
                    <h2 className="mb-2 text-lg font-bold">対応待ちの異常</h2>
                    {findings.length === 0 && <p className="text-muted">ありません</p>}
                    <ul className="space-y-2">
                        {findings.map((f) => (
                            <li key={f.id}>
                                <span className="font-semibold text-bad">{f.label}</span> {f.comment ?? f.value}
                                <div className="text-sm text-muted">
                                    {f.machine} ／ {dateTime(f.at)} {f.inspector}
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
                <section className="card p-4">
                    <h2 className="mb-2 text-lg font-bold">点検で見つけて直したもの（この1週間）</h2>
                    {resolved.length === 0 && <p className="text-muted">まだありません</p>}
                    <ul className="space-y-2">
                        {resolved.map((f) => (
                            <li key={f.id}>
                                <span className="font-semibold text-good">✓ {f.label}</span> {f.resolution}
                                <div className="text-sm text-muted">
                                    {f.machine} ／ 見つけた人 {f.inspector}
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
            </div>
        </div>
    );
}
