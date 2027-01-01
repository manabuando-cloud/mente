import { Link, router } from '@inertiajs/react';
import DowntimeButtons from '@/Components/DowntimeButtons';
import MaintenanceTabs from '@/Components/MaintenanceTabs';
import AppLayout from '@/Layouts/AppLayout';
import { yen } from '@/lib/format';

type Sum = { failures: number; days: number; days_filled: number; cost: number; cost_filled: number };
type Props = {
    months: (Sum & { month: string; inspections: number; found: number })[];
    current: Sum;
    previous: Sum;
    found: number;
    missing: { id: string; machine: string; date: string; symptom: string }[];
};

const rate = (filled: number, all: number) => (all ? Math.round((filled / all) * 100) : 0);

export default function MaintenanceEffect({ months, current, previous, found, missing }: Props) {
    const max = Math.max(1, ...months.map((m) => m.failures));
    const fill = rate(current.days_filled, current.failures);

    return (
        <AppLayout title="予防保全">
            <MaintenanceTabs />

            <div className="mb-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Tile label="故障（直近12か月）" value={`${current.failures}件`} sub={`その前の12か月 ${previous.failures}件`} />
                <Tile label="日常点検で見つけた異常" value={`${found}件`} sub="故障になる前に気づけたもの" />
                <Tile label="停止日数" value={`${current.days}日`} sub={`入力率 ${fill}%（前の12か月 ${previous.days}日・${rate(previous.days_filled, previous.failures)}%）`} />
                <Tile label="費用" value={yen(current.cost)} sub={`入力率 ${rate(current.cost_filled, current.failures)}%（前の12か月 ${yen(previous.cost)}・${rate(previous.cost_filled, previous.failures)}%）`} />
            </div>
            <p className="mb-6 text-xs text-muted">
                {fill < 80 && '停止日数の入力率が低いうちは、合計を前の年と比べても正しく判断できません。下の一覧から入れてください。'}
                報告書の取込みが遅れている月は、故障も点検も少なく見えます。
            </p>

            {missing.length > 0 && (
                <section className="mb-8">
                    <h2 className="font-bold">止まっていた長さが分からない故障</h2>
                    <p className="mb-2 text-xs text-muted">直近4か月の分です。だいたいで構いません。1日は8時間の稼働として数えます。</p>
                    <div className="card divide-y divide-line">
                        {missing.map((c) => (
                            <div key={c.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 p-3 text-sm">
                                <div className="min-w-56 flex-1">
                                    <div className="text-xs text-muted tabular-nums">
                                        {c.date} {c.machine}
                                    </div>
                                    <Link href={`/cases/${c.id}`} className="line-clamp-2 hover:text-accent-ink">
                                        {c.symptom}
                                    </Link>
                                </div>
                                <DowntimeButtons onPick={(days) => router.put(`/maintenance/downtime/${c.id}`, { days }, { preserveScroll: true })} />
                            </div>
                        ))}
                    </div>
                </section>
            )}

            <section>
                <h2 className="mb-2 font-bold">月ごとの推移</h2>
                <div className="card overflow-x-auto">
                    <table className="w-full min-w-[36rem] text-sm tabular-nums">
                        <thead className="text-xs text-muted">
                            <tr>
                                <th className="p-3 text-left font-medium">月</th>
                                <th className="p-3 text-left font-medium">故障</th>
                                <th className="p-3 text-right font-medium">定期点検</th>
                                <th className="p-3 text-right font-medium">日常点検で発見</th>
                                <th className="p-3 text-right font-medium">停止日数</th>
                                <th className="p-3 text-right font-medium">費用</th>
                            </tr>
                        </thead>
                        <tbody>
                            {months.map((m) => (
                                <tr key={m.month} className="border-t border-line">
                                    <td className="p-3 whitespace-nowrap">{m.month.replace('-', '年')}月</td>
                                    <td className="w-2/5 p-3">
                                        <span className="flex items-center gap-2">
                                            <span className="h-3 rounded-r-[4px] bg-series-1" style={{ width: `${(m.failures / max) * 80}%` }} />
                                            {m.failures}件
                                        </span>
                                    </td>
                                    <td className="p-3 text-right">{m.inspections || '—'}</td>
                                    <td className="p-3 text-right">{m.found || '—'}</td>
                                    <td className="p-3 text-right">{m.days_filled ? `${m.days}日` : '—'}</td>
                                    <td className="p-3 text-right">{m.cost_filled ? yen(m.cost) : '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>
        </AppLayout>
    );
}

function Tile({ label, value, sub }: { label: string; value: string; sub: string }) {
    return (
        <div className="card p-4">
            <div className="text-xs text-muted">{label}</div>
            <div className="mt-1 text-xl font-bold tabular-nums">{value}</div>
            <div className="text-xs text-muted">{sub}</div>
        </div>
    );
}
