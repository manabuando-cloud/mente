import { Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { dateTime } from '@/lib/format';
import type { Machine } from '@/types';

type Trend = { label: string; unit: string | null; min: number | null; max: number | null; range: string | null; points: { at: string; value: number; ok: boolean }[]; stuck: boolean };
type CheckRow = {
    id: number;
    at: string;
    inspector: string;
    photo_url: string | null;
    doubts: string[];
    results: { label: string; value: string; ok: boolean; comment: string | null; resolution: string | null }[];
};

export default function CheckHistory({ machine, trends, checks }: { machine: Machine; trends: Trend[]; checks: CheckRow[] }) {
    return (
        <AppLayout
            title={`日常点検の記録`}
            actions={
                <>
                    <Link href={`/checks/${encodeURIComponent(machine.id)}`} className="btn btn-primary">
                        点検する
                    </Link>
                    <Link href="/checks" className="btn">
                        一覧へ
                    </Link>
                </>
            }
        >
            <p className="mb-4 text-lg font-bold">{machine.name}</p>

            {trends.length > 0 && (
                <div className="mb-6 grid gap-4 md:grid-cols-2">
                    {trends.map((t) => (
                        <section key={t.label} className="card p-4">
                            <h2 className="text-sm font-bold">
                                {t.label}
                                {t.unit && `（${t.unit}）`}
                                <span className="ml-2 font-normal text-muted">{t.range ? `正常 ${t.range}` : '正常範囲は未設定'}</span>
                            </h2>
                            <LineChart t={t} />
                            {t.stuck && <p className="mt-2 text-xs text-warn">⚠ 直近5回が全く同じ値です。計器が止まっているか、読まずに入力している可能性があります（管理者にだけ表示）</p>}
                        </section>
                    ))}
                </div>
            )}

            <div className="space-y-3">
                {checks.length === 0 && <p className="card p-6 text-center text-sm text-muted">まだ記録がありません</p>}
                {checks.map((c) => (
                    <article key={c.id} className="card flex flex-wrap gap-4 p-4 text-sm">
                        <div className="min-w-60 flex-1">
                            <div className="text-muted tabular-nums">
                                {dateTime(c.at)} <span className="text-ink-2">{c.inspector}</span>
                            </div>
                            <ul className="mt-2 space-y-1">
                                {c.results.map((r, i) => (
                                    <li key={i}>
                                        <span className={r.ok ? 'text-ink-2' : 'font-medium text-bad'}>
                                            {r.label}：{r.value}
                                        </span>
                                        {r.comment && <span className="text-ink-2"> — {r.comment}</span>}
                                        {!r.ok && <span className={`ml-2 text-xs ${r.resolution ? 'text-good' : 'text-warn'}`}>{r.resolution ? `✓ 対応: ${r.resolution}` : '対応待ち'}</span>}
                                    </li>
                                ))}
                            </ul>
                            {c.doubts.length > 0 && <p className="mt-2 text-xs text-warn">⚠ {c.doubts.join('・')}（管理者にだけ表示）</p>}
                        </div>
                        {c.photo_url && (
                            <a href={c.photo_url} target="_blank" rel="noreferrer">
                                <img src={c.photo_url} alt="点検の写真" className="size-24 rounded-md border border-line object-cover" loading="lazy" />
                            </a>
                        )}
                    </article>
                ))}
            </div>
        </AppLayout>
    );
}

/** 数値の推移。正常範囲を帯で示し、外れた点だけ色を変える */
function LineChart({ t }: { t: Trend }) {
    if (t.points.length < 2) return <p className="py-6 text-center text-sm text-muted">2回以上記録するとグラフが出ます</p>;
    const values = [...t.points.map((p) => p.value), ...[t.min, t.max].filter((v): v is number => v != null)];
    const [lo, hi] = [Math.min(...values), Math.max(...values)];
    const pad = (hi - lo || Math.abs(hi) || 1) * 0.12;
    const [W, H] = [400, 130];
    const x = (i: number) => 4 + (i / (t.points.length - 1)) * (W - 8);
    const y = (v: number) => H - ((v - (lo - pad)) / (hi - lo + pad * 2)) * H;
    const top = t.max != null ? y(t.max) : 0;
    const bottom = t.min != null ? y(t.min) : H;
    const last = t.points[t.points.length - 1];

    return (
        <figure className="mt-3">
            <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="img" aria-label={`${t.label}の推移。最新 ${last.value}${t.unit ?? ''}`}>
                {t.range && <rect x={0} y={top} width={W} height={Math.max(0, bottom - top)} className="fill-good-soft" />}
                <polyline points={t.points.map((p, i) => `${x(i)},${y(p.value)}`).join(' ')} fill="none" className="stroke-series-1" strokeWidth={2} />
                {t.points.map((p, i) => (
                    <circle key={i} cx={x(i)} cy={y(p.value)} r={3.5} className={p.ok ? 'fill-series-1' : 'fill-bad'}>
                        <title>{`${dateTime(p.at)} ${p.value}${t.unit ?? ''}`}</title>
                    </circle>
                ))}
            </svg>
            <figcaption className="mt-1 flex justify-between text-xs text-muted tabular-nums">
                <span>{dateTime(t.points[0].at)}</span>
                <span>
                    最新 {last.value}
                    {t.unit}
                </span>
            </figcaption>
        </figure>
    );
}
