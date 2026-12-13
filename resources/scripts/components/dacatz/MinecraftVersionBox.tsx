import { useEffect, useState } from 'react';
import { toast } from 'sonner';

import { httpErrorToHuman } from '@/api/http';
import {
    compareVersions,
    getServerMinecraftVersions,
    setServerMinecraftVersion,
    useServerMinecraft,
} from '@/api/dacatz/minecraft';
import { Dialog } from '@/components/elements/dialog';
import TitledGreyBox from '@/components/elements/TitledGreyBox';
import { Button } from '@/components/ui/button';

import { usePermissions } from '@/plugins/usePermissions';
import { ServerContext } from '@/state/server';

import MinecraftVersionSelect from './MinecraftVersionSelect';

const sourceText: Record<string, string> = {
    log: 'from the server log',
    files: "from the server's files",
    variable: 'from its version setting',
    latest: 'guessed',
};

const selectClass =
    'w-full rounded-full border border-mocha-400 bg-mocha-600 px-3 py-1.5 text-sm text-cream-400 focus:outline-none';

/** The Minecraft version on the server Settings page: what it runs, and the picker to change it. */
const MinecraftVersionBox = () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const { data, mutate } = useServerMinecraft(uuid);
    const [canChange, canReinstall] = usePermissions(['startup.update', 'settings.reinstall']);
    const [version, setVersion] = useState('');
    const [reinstall, setReinstall] = useState(true);
    const [saving, setSaving] = useState(false);
    const [confirming, setConfirming] = useState(false);

    useEffect(() => {
        if (data?.variable) setVersion(data.variable.value.toLowerCase() === 'latest' ? 'latest' : data.variable.value);
    }, [data?.variable?.value]);

    if (!uuid || !data || (data.version === null && !data.variable)) return null;

    const editable = data.picker && !!data.variable?.editable && canChange;
    const current = data.variable?.value ?? '';
    const changed = version !== '' && version !== (current.toLowerCase() === 'latest' ? 'latest' : current);
    // Only a real version can be a downgrade; "latest" never is.
    const downgrade =
        changed && version !== 'latest' && data.version !== null && compareVersions(version, data.version) < 0;

    const save = (confirmDowngrade: boolean) => {
        setSaving(true);
        setServerMinecraftVersion(uuid, {
            version,
            reinstall: reinstall && !!canReinstall,
            confirm_downgrade: confirmDowngrade,
        })
            .then((state) => {
                mutate(state, false);
                setConfirming(false);
                toast.success(
                    reinstall && canReinstall
                        ? `Minecraft ${version} set. The server is reinstalling.`
                        : `Minecraft ${version} set. Reinstall the server to switch to it.`,
                );
            })
            .catch((error) => toast.error(httpErrorToHuman(error)))
            .then(() => setSaving(false));
    };

    return (
        <TitledGreyBox title={'Minecraft version'}>
            <div className='flex flex-col gap-4 text-sm'>
                <div className='flex flex-wrap items-center justify-between gap-x-4 gap-y-1'>
                    <span>Runs</span>
                    <span>
                        {data.version ? `Minecraft ${data.version}` : 'Unknown'}
                        {data.source && data.source !== 'latest' && (
                            <span className='text-cream-400/50'> · {sourceText[data.source] ?? data.source}</span>
                        )}
                    </span>
                </div>
                {data.guessed && (
                    <p className='text-xs text-amber-200'>
                        Version guessed: the version setting says &quot;latest&quot; and the server hasn&apos;t started
                        yet, so this is the newest release right now. Mods and Cord use it until the server starts once
                        and the panel can see the real version.
                    </p>
                )}

                {editable && !data.guessed && data.version && current.toLowerCase() === 'latest' && (
                    <p className='text-xs text-cream-400/70'>
                        The version setting is &quot;latest&quot;, so a reinstall would move this server to the newest
                        release. Pick {data.version} to keep it where it is.
                    </p>
                )}

                {editable && (
                    <>
                        <MinecraftVersionSelect
                            load={(snapshots) => getServerMinecraftVersions(uuid, snapshots)}
                            value={version}
                            onChange={setVersion}
                            selectClassName={selectClass}
                            disabled={saving}
                        />
                        {canReinstall && (
                            <label className='flex min-h-8 items-center gap-2'>
                                <input
                                    type='checkbox'
                                    checked={reinstall}
                                    onChange={(e) => setReinstall(e.target.checked)}
                                />
                                Reinstall now to switch to it
                            </label>
                        )}
                        <p className='text-xs text-cream-400/70'>
                            Changing versions can break worlds and mods: back up first. Worlds can&apos;t be opened by
                            an older version.
                        </p>
                        <div className='flex justify-end'>
                            <Button
                                disabled={!changed || saving}
                                onClick={() => (downgrade ? setConfirming(true) : save(false))}
                            >
                                Save
                            </Button>
                        </div>
                        <Dialog.Confirm
                            open={confirming}
                            onClose={() => setConfirming(false)}
                            title={`Downgrade to ${version}?`}
                            confirm={'Downgrade'}
                            loading={saving}
                            onConfirmed={() => save(true)}
                        >
                            This server runs Minecraft {data.version}. Opening its world in {version} can corrupt it or
                            lose blocks and items that don&apos;t exist in the older version. Mods built for{' '}
                            {data.version} won&apos;t load. Make a backup before you continue.
                        </Dialog.Confirm>
                    </>
                )}
            </div>
        </TitledGreyBox>
    );
};

export default MinecraftVersionBox;
