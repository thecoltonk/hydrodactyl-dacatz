import { useEffect, useState } from 'react';
import { toast } from 'sonner';

import { httpErrorToHuman } from '@/api/http';
import { type SleepMode, updateSleep, useSleep } from '@/api/dacatz/sleep';
import TitledGreyBox from '@/components/elements/TitledGreyBox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { ServerContext } from '@/state/server';

import { useSleepAccess } from './useSleepAccess';

/** Auto-sleep on the server Settings page. */
const SleepBox = () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const visible = useSleepAccess();
    const { data, mutate } = useSleep(uuid, visible);
    const [mode, setMode] = useState<SleepMode>('plan');
    const [minutes, setMinutes] = useState('');
    const [wakeOnJoin, setWakeOnJoin] = useState(false);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!data) return;
        setMode(data.mode);
        setMinutes(data.server_minutes ? String(data.server_minutes) : '');
        setWakeOnJoin(data.doorbell?.wake_on_join ?? false);
    }, [data?.mode, data?.server_minutes, data?.doorbell?.wake_on_join]);

    if (!visible || !data || !uuid) return null;

    const save = () => {
        setSaving(true);
        // Only send wake on join when the owner changed it, so the plan default keeps applying otherwise.
        const wake = data.doorbell && wakeOnJoin !== data.doorbell.wake_on_join ? wakeOnJoin : undefined;
        updateSleep(uuid, mode, minutes.trim() === '' ? null : Number(minutes), wake)
            .then((state) => {
                mutate(state, false);
                toast.success('Auto-sleep saved.');
            })
            .catch((error) => toast.error(httpErrorToHuman(error)))
            .then(() => setSaving(false));
    };

    const options: { value: SleepMode; label: string }[] = [
        {
            value: 'plan',
            label: data.plan_minutes ? `Follow my plan (sleep after ${data.plan_minutes} min)` : 'Follow my plan (off)',
        },
        { value: 'on', label: 'Sleep when nobody is online' },
        { value: 'off', label: 'Never sleep' },
    ];

    // "Follow my plan" with a plan that has no auto-sleep means it never sleeps:
    // then the minutes and wake-on-join settings would do nothing.
    const willSleep = mode === 'on' || (mode === 'plan' && !!data.plan_minutes);

    return (
        <TitledGreyBox title={'Auto-sleep'}>
            <div className='flex flex-col gap-4 text-sm'>
                <p className='text-cream-400/70'>
                    Stops the server after a while with nobody online, so its RAM and CPU are free for your other
                    servers. Start it again from the panel (or the link Wisard DMs you) when you want to play.
                </p>
                {!data.supported && (
                    <p className='text-xs text-amber-200'>The panel can&apos;t count players on this server type.</p>
                )}

                <div className='flex items-center justify-between'>
                    <span>Right now</span>
                    <span>
                        {data.sleeping
                            ? 'Asleep'
                            : data.enabled
                              ? `Sleeps after ${data.minutes} min with nobody online`
                              : 'Never sleeps'}
                    </span>
                </div>

                <div className='flex flex-col gap-2'>
                    {options.map((option) => (
                        <label key={option.value} className='flex min-h-8 items-center gap-2'>
                            <input
                                type='radio'
                                name='dacatz-sleep-mode'
                                checked={mode === option.value}
                                onChange={() => setMode(option.value)}
                            />
                            {option.label}
                        </label>
                    ))}
                </div>
                {willSleep && (
                    <label className='flex flex-col gap-1'>
                        <span>Minutes with nobody online</span>
                        <Input
                            type='number'
                            min={data.min_minutes}
                            value={minutes}
                            onChange={(e) => setMinutes(e.target.value)}
                            placeholder={`Default: ${data.plan_minutes ?? data.default_minutes}`}
                        />
                    </label>
                )}

                {data.doorbell && willSleep && (
                    <div className='flex flex-col gap-1'>
                        <label className='flex min-h-8 items-center gap-2'>
                            <input
                                type='checkbox'
                                checked={wakeOnJoin}
                                onChange={(e) => setWakeOnJoin(e.target.checked)}
                            />
                            Wake when someone joins
                        </label>
                        <p className='text-xs text-cream-400/70'>
                            While asleep, the server list shows it as sleeping. The first player to join is kicked with
                            &quot;rejoin in about a minute&quot; while it starts. Java Edition only.
                        </p>
                        {data.doorbell.paused_until && (
                            <p className='text-xs text-amber-200'>
                                Paused until {new Date(data.doorbell.paused_until).toLocaleTimeString()} after too many
                                joins from players who didn&apos;t stay.
                            </p>
                        )}
                    </div>
                )}

                <div className='flex justify-end'>
                    <Button variant='secondary' disabled={saving} onClick={save}>
                        Save
                    </Button>
                </div>
            </div>
        </TitledGreyBox>
    );
};

export default SleepBox;
