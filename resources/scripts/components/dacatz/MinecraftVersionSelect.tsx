import { useEffect, useState } from 'react';

import { httpErrorToHuman } from '@/api/http';
import type { MinecraftVersionList } from '@/api/dacatz/minecraft';

import { cn } from '@/lib/utils';

interface Props {
    /** Fetches the list; called again when "show snapshots" changes. */
    load: (snapshots: boolean) => Promise<MinecraftVersionList>;
    /** A version id, or "latest". */
    value: string;
    onChange: (value: string) => void;
    /** Reload when this changes (e.g. a different egg). */
    reloadKey?: string | number;
    selectClassName?: string;
    disabled?: boolean;
    id?: string;
}

/**
 * Minecraft version dropdown: releases by default, snapshots behind a toggle,
 * and "Latest" (pinned to a real version when the server installs).
 */
const MinecraftVersionSelect = ({ load, value, onChange, reloadKey, selectClassName, disabled, id }: Props) => {
    const [snapshots, setSnapshots] = useState(false);
    const [list, setList] = useState<MinecraftVersionList | null>(null);
    const [error, setError] = useState('');

    useEffect(() => {
        let cancelled = false;
        setError('');
        load(snapshots)
            .then((data) => !cancelled && setList(data))
            .catch((e) => !cancelled && setError(httpErrorToHuman(e) || 'Could not load the Minecraft versions.'));
        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [snapshots, reloadKey]);

    const versions = list?.versions ?? [];
    // Keep a value that isn't in the list (e.g. a snapshot while snapshots are hidden) selectable.
    const missing = value !== 'latest' && value !== '' && !versions.some((v) => v.id === value);

    return (
        <div className='flex flex-col gap-1.5'>
            <select
                id={id}
                className={cn('min-h-8', selectClassName)}
                value={value}
                disabled={disabled || (!list && !error)}
                onChange={(event) => onChange(event.target.value)}
            >
                {!list && !error && <option value={value}>Loading versions…</option>}
                <option value='latest'>Latest{list?.latest ? ` (${list.latest} right now)` : ''}</option>
                {missing && <option value={value}>{value}</option>}
                {versions.map((version) => (
                    <option key={version.id} value={version.id}>
                        {version.id}
                        {version.type === 'snapshot' ? ' (snapshot)' : ''}
                    </option>
                ))}
            </select>
            <label className='flex min-h-8 items-center gap-2 text-xs text-cream-400/70'>
                <input type='checkbox' checked={snapshots} onChange={(e) => setSnapshots(e.target.checked)} />
                Show snapshots and pre-releases
            </label>
            {error && <p className='text-xs text-amber-200'>{error}</p>}
        </div>
    );
};

export default MinecraftVersionSelect;
