import { useState } from 'react';
import { toast } from 'sonner';

import { httpErrorToHuman } from '@/api/http';
import { type OptimizeState, optimizeAction, setOptimizeEnabled, useOptimize } from '@/api/dacatz/optimize';
import TitledGreyBox from '@/components/elements/TitledGreyBox';
import { Button } from '@/components/ui/button';

import { ServerContext } from '@/state/server';

import { useOptimizeAccess } from './useOptimizeAccess';

const statusText: Record<NonNullable<OptimizeState['status']>, string> = {
    pending: 'Waiting for the server to finish installing…',
    running: 'Adding performance mods and tuning settings…',
    awaiting_boot: 'Done. Watching the next start to make sure it boots.',
    done: 'Optimized',
    rolled_back: 'Rolled back after a crash',
    failed: 'Failed',
    skipped: 'Nothing to optimize',
    undone: 'Not applied',
};

/** Auto-optimize on the server Settings page. */
const OptimizeBox = () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const visible = useOptimizeAccess();
    const { data, mutate } = useOptimize(uuid, visible);
    const [busy, setBusy] = useState(false);

    if (!visible || !data || !uuid) return null;

    const act = (promise: Promise<OptimizeState>, message: string) => {
        setBusy(true);
        promise
            .then((state) => {
                mutate(state, false);
                toast.success(message);
            })
            .catch((error) => toast.error(httpErrorToHuman(error)))
            .then(() => setBusy(false));
    };

    const working = data.status === 'pending' || data.status === 'running';
    const { changes } = data;

    return (
        <TitledGreyBox title={'Auto-optimize'}>
            <div className='flex flex-col gap-4 text-sm'>
                <p className='text-cream-400/70'>
                    Adds server-side performance mods that fit this server (or tunes Paper/Spigot), sizes the Java heap
                    to the memory limit, scales simulation distance to the CPU limit and pre-generates the spawn area.
                    Runs after the server is created and after each modpack install. If the next start crashes, the
                    added mods are removed again.
                </p>

                <div className='flex items-center justify-between'>
                    <span>Status</span>
                    <span className={data.status === 'rolled_back' || data.status === 'failed' ? 'text-amber-200' : ''}>
                        {data.status ? statusText[data.status] : 'Never run'}
                        {data.loader && data.minecraft ? ` (${data.loader} ${data.minecraft})` : ''}
                    </span>
                </div>
                {data.notice && <p className='text-xs text-amber-200'>{data.notice}</p>}

                {data.added.length > 0 && (
                    <div>
                        <p className='mb-1'>Added</p>
                        <ul className='list-disc pl-5 text-xs text-cream-400/70'>
                            {data.added.map((mod) => (
                                <li key={mod.file}>
                                    {mod.title} <code>{mod.file}</code>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                {(changes.jvm_heap_mb || changes.simulation_distance || changes.paper || changes.pregen) && (
                    <ul className='list-disc pl-5 text-xs text-cream-400/70'>
                        {changes.jvm_heap_mb && <li>Java heap: {changes.jvm_heap_mb} MB with Aikar&apos;s flags</li>}
                        {changes.simulation_distance && <li>Simulation distance: {changes.simulation_distance}</li>}
                        {Array.isArray(changes.paper) && <li>Tuned {changes.paper.join(' and ')}</li>}
                        {changes.paper === 'after_first_boot' && <li>Paper/Spigot tuning: after the first start</li>}
                        {changes.pregen && (
                            <li>
                                Chunky pregen ({changes.pregen.radius} blocks):{' '}
                                {changes.pregen.state === 'queued' ? 'starts after the first boot' : changes.pregen.state}
                            </li>
                        )}
                    </ul>
                )}
                {data.skipped.length > 0 && (
                    <details className='text-xs text-cream-400/70'>
                        <summary className='cursor-pointer'>Skipped ({data.skipped.length})</summary>
                        <ul className='mt-1 list-disc pl-5'>
                            {data.skipped.map((mod) => (
                                <li key={mod.slug}>
                                    {mod.title}: {mod.reason}
                                </li>
                            ))}
                        </ul>
                    </details>
                )}

                <div className='flex flex-wrap justify-end gap-2'>
                    {(data.added.length > 0 || data.jvm_tuned) && (
                        <Button
                            variant='secondary'
                            disabled={busy || working}
                            onClick={() => act(optimizeAction(uuid, 'undo'), 'Removed the added mods and JVM flags.')}
                        >
                            Undo
                        </Button>
                    )}
                    <Button
                        variant='secondary'
                        disabled={busy || working}
                        onClick={() => act(optimizeAction(uuid, 'run'), 'Auto-optimize will run within a minute.')}
                    >
                        {data.status ? 'Run again' : 'Run now'}
                    </Button>
                    <Button
                        variant='secondary'
                        disabled={busy}
                        onClick={() =>
                            act(
                                setOptimizeEnabled(uuid, !data.enabled),
                                data.enabled ? 'Auto-optimize is off for this server.' : 'Auto-optimize is on.',
                            )
                        }
                    >
                        {data.enabled ? 'Turn off' : 'Turn on'}
                    </Button>
                </div>
            </div>
        </TitledGreyBox>
    );
};

export default OptimizeBox;
