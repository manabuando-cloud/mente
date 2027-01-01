/** 機械が止まっていた長さを1回押すだけで入れる（1日 = 8時間の稼働） */
const OPTIONS: [number, string][] = [
    [0, '止まらなかった'],
    [0.25, '2時間'],
    [0.5, '半日'],
    [1, '1日'],
    [2, '2日'],
    [5, '5日'],
];

export default function DowntimeButtons({ value, onPick }: { value?: string; onPick: (days: number) => void }) {
    return (
        <div className="flex flex-wrap gap-1.5" role="group" aria-label="止まっていた長さ">
            {OPTIONS.map(([d, label]) => {
                const active = value !== undefined && value !== '' && Number(value) === d;
                return (
                    <button
                        key={d}
                        type="button"
                        aria-pressed={active}
                        className={`rounded-md border px-2 py-1 text-xs ${active ? 'border-accent bg-accent-soft text-accent-ink' : 'border-line hover:bg-surface-2'}`}
                        onClick={() => onPick(d)}
                    >
                        {label}
                    </button>
                );
            })}
        </div>
    );
}
