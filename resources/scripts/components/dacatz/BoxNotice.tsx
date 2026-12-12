import type { BoxFree } from '@/api/dacatz/box';

const gb = (mib: number) => Math.round((mib / 1024) * 10) / 10;
const cores = (percent: number) => Math.round(percent) / 100;

/**
 * "This machine has X GB RAM and Y cores free" for the create/resize dialogs
 * when the box guard is on.
 */
export default function BoxNotice({ box, creating = false }: { box: BoxFree | null | undefined; creating?: boolean }) {
    if (!box) return null;
    const tight = box.cap_memory > 0 && box.memory / box.cap_memory < 0.15;

    return (
        <p
            className={`rounded-xl border px-3 py-2 text-xs ${
                tight ? 'border-amber-400/40 bg-amber-400/10 text-amber-200' : 'border-mocha-300/50 text-cream-400/70'
            }`}
        >
            {creating ? 'The roomiest machine has' : 'This server’s machine has'} <strong>{gb(box.memory)} GB RAM</strong>
            {box.cpu !== null && (
                <>
                    {' '}
                    and <strong>{cores(box.cpu)} cores</strong>
                </>
            )}{' '}
            free for it (of {gb(box.cap_memory)} GB
            {box.cap_memory > 0 && box.cap_cpu !== null ? ` / ${cores(box.cap_cpu)} cores` : ''} it can hand out).
        </p>
    );
}
