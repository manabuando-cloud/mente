import { Link, usePage } from '@inertiajs/react';

/** 予防保全の画面の切り替え */
export default function MaintenanceTabs() {
    const url = usePage().url;

    return (
        <nav className="mb-5 flex gap-1" aria-label="予防保全">
            {[
                ['/maintenance', '期限・やり残し'],
                ['/checks', '日常点検'],
                ['/maintenance/effect', '効果'],
            ].map(([href, label]) => {
                const active = href === '/maintenance' ? url.split('?')[0] === href : url.startsWith(href);
                return (
                    <Link
                        key={href}
                        href={href}
                        aria-current={active ? 'page' : undefined}
                        className={`rounded-md px-3 py-1.5 text-sm font-medium ${active ? 'bg-accent-soft text-accent-ink' : 'text-ink-2 hover:bg-surface-2'}`}
                    >
                        {label}
                    </Link>
                );
            })}
        </nav>
    );
}
