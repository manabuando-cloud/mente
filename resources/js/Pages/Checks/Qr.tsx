import { Head, Link } from '@inertiajs/react';
import QRCode from 'qrcode';
import { useEffect, useState } from 'react';

type M = { id: string; model: string; site: string | null; url: string };

/** 機械に貼るQRコード。印刷用なので常に白地・黒文字にする */
export default function CheckQr({ machines }: { machines: M[] }) {
    return (
        <div className="min-h-screen bg-white p-6 text-black">
            <Head title="点検用QRコード" />
            <div className="mb-6 flex flex-wrap items-center gap-3 print:hidden">
                <button className="btn btn-primary" onClick={() => window.print()}>
                    印刷する
                </button>
                <Link href="/checks" className="btn">
                    戻る
                </Link>
                <p className="text-sm">切り取って、各機械の見やすい場所に貼ってください。スマホのカメラで読むと、その機械の点検画面が開きます。</p>
            </div>
            <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
                {machines.map((m) => (
                    <div key={m.id} className="break-inside-avoid rounded border border-gray-400 p-4 text-center">
                        <div className="text-sm font-bold">日常点検</div>
                        <Code url={m.url} label={m.id} />
                        <div className="font-bold">{m.model}</div>
                        <div className="text-sm">{m.id}</div>
                        {m.site && <div className="text-xs">{m.site}</div>}
                    </div>
                ))}
            </div>
        </div>
    );
}

function Code({ url, label }: { url: string; label: string }) {
    const [src, setSrc] = useState<string>();
    useEffect(() => {
        void QRCode.toDataURL(url, { width: 480, margin: 1, errorCorrectionLevel: 'M' }).then(setSrc);
    }, [url]);

    return src ? <img src={src} alt={`${label} の点検用QRコード`} className="mx-auto my-2 w-40" /> : <div className="mx-auto my-2 size-40" />;
}
