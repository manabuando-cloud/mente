export const yen = (n: number | null | undefined) => (n == null ? '—' : `¥${n.toLocaleString('ja-JP')}`);

export const num = (n: number | null | undefined) => (n == null ? '—' : n.toLocaleString('ja-JP'));

export const dateTime = (iso: string | null | undefined) =>
    iso ? new Date(iso).toLocaleString('ja-JP', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }) : '';

/** URLクエリ用に空の値を落とす */
export const compact = <T extends Record<string, unknown>>(o: T) =>
    Object.fromEntries(Object.entries(o).filter(([, v]) => v !== '' && v != null)) as Partial<T>;

/** 停止日数。1日に満たないものは時間で表す（1日 = 8時間の稼働） */
export const downtime = (days: number | null | undefined) =>
    days == null ? null : days === 0 ? '止まらなかった' : days < 1 ? `${Math.round(days * 8 * 10) / 10}時間` : `${days}日`;
