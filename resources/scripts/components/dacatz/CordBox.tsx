import { useStoreState } from 'easy-peasy';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

import { httpErrorToHuman } from '@/api/http';
import { type CordState, updateCord, useCord } from '@/api/dacatz/cord';
import TitledGreyBox from '@/components/elements/TitledGreyBox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { useServerExtension } from '@/lib/dacatz/extensions';

import { ServerContext } from '@/state/server';

const statusText: Record<CordState['cord']['status'], string> = {
    installing: 'Setting up: downloading Simple Discord Link and writing its config…',
    active: 'On',
    removing: 'Removing the mod and its config…',
    off: 'Off',
    failed: 'Something went wrong',
};

/**
 * Cord on the server Settings page: bridge Minecraft chat to a Discord
 * channel (Simple Discord Link). Owners and admins only.
 */
const CordBox = () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const isOwner = ServerContext.useStoreState((state) => state.server.data?.isOwner);
    const eggFeatures = ServerContext.useStoreState((state) => state.server.data?.eggFeatures) ?? [];
    const rootAdmin = useStoreState((state) => state.user.data?.rootAdmin);
    const hasCord = useServerExtension('cord');
    const moddable = eggFeatures.some((feature) => /^mod\//i.test(feature));
    const visible = hasCord && moddable && Boolean(isOwner || rootAdmin);

    const { data, mutate } = useCord(uuid, visible);
    const [channel, setChannel] = useState('');
    const [name, setName] = useState('');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!data) return;
        setChannel(data.cord.channel_id ?? '');
        setName(data.cord.server_name ?? '');
    }, [data?.cord.channel_id, data?.cord.server_name]);

    if (!visible || !data || !uuid) return null;

    const busy = data.cord.status === 'installing' || data.cord.status === 'removing';
    const on = data.cord.enabled;

    const save = (enabled: boolean) => {
        setSaving(true);
        updateCord(uuid, { enabled, channel_id: channel.trim() || null, server_name: name.trim() || null })
            .then((state) => {
                mutate(state, false);
                if (enabled && !on) toast.success('Cord is being set up. The server restarts if it is running.');
                else if (!enabled && on) toast.success('Cord is being removed.');
                else toast.success('Cord settings saved. They apply on the next restart.');
            })
            .catch((error) => toast.error(httpErrorToHuman(error)))
            .then(() => setSaving(false));
    };

    return (
        <TitledGreyBox title={'Cord: Discord chat bridge'}>
            <div className='flex flex-col gap-4 text-sm'>
                <p className='text-cream-400/70'>
                    Relays chat, joins, deaths and start/stop messages between this server and a Discord channel, using
                    the Simple Discord Link mod. Turning it on adds the mod to <code>/mods</code> and restarts the server
                    if it is running; turning it off removes the mod and its config again.
                </p>

                {!data.configured && (
                    <p className='rounded-xl border border-amber-400/40 bg-amber-400/10 px-3 py-2 text-xs text-amber-200'>
                        An admin needs to add the Cord bot token before Cord can be turned on.
                    </p>
                )}
                {data.unsupported && !on && (
                    <p className='rounded-xl border border-mocha-300/50 px-3 py-2 text-xs text-cream-400/70'>
                        {data.unsupported}
                    </p>
                )}

                <div className='flex items-center justify-between'>
                    <span>Status</span>
                    <span className={data.cord.status === 'failed' ? 'text-red-300' : ''}>
                        {statusText[data.cord.status]}
                        {data.cord.status === 'active' && data.primary ? ' (primary: posts bot status)' : ''}
                    </span>
                </div>
                {data.cord.error && <p className='text-xs text-red-300'>{data.cord.error}</p>}
                {data.cord.jar && (
                    <div className='flex items-center justify-between text-xs text-cream-400/70'>
                        <span>Build</span>
                        <code>{data.cord.jar}</code>
                    </div>
                )}

                <label className='flex flex-col gap-1'>
                    <span>Discord channel ID</span>
                    <Input
                        inputMode='numeric'
                        value={channel}
                        onChange={(e) => setChannel(e.target.value)}
                        placeholder={data.defaults.channel_id ? `Default: ${data.defaults.channel_id}` : 'Required'}
                    />
                </label>
                <label className='flex flex-col gap-1'>
                    <span>Name in Discord</span>
                    <Input
                        maxLength={64}
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        placeholder={`Default: ${data.defaults.server_name}`}
                    />
                </label>

                <div className='flex justify-end gap-2'>
                    {!on && data.cord.status === 'failed' && data.cord.jar && (
                        <Button variant='secondary' disabled={saving || busy} onClick={() => save(false)}>
                            Retry removal
                        </Button>
                    )}
                    {on && (
                        <Button variant='secondary' disabled={saving || busy} onClick={() => save(true)}>
                            {data.cord.status === 'failed' ? 'Try again' : 'Save'}
                        </Button>
                    )}
                    <Button
                        variant={on ? 'secondary' : 'default'}
                        disabled={saving || busy || (!on && (!data.configured || Boolean(data.unsupported)))}
                        onClick={() => save(!on)}
                    >
                        {on ? 'Turn Cord off' : 'Turn Cord on'}
                    </Button>
                </div>
            </div>
        </TitledGreyBox>
    );
};

export default CordBox;
