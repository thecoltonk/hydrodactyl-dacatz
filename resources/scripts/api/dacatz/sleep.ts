import useSWR from 'swr';

import http from '@/api/http';

export type SleepMode = 'plan' | 'on' | 'off';

export interface SleepState {
    enabled: boolean;
    minutes: number;
    source: 'server' | 'plan' | 'off';
    plan_minutes: number | null;
    mode: SleepMode;
    server_minutes: number | null;
    default_minutes: number;
    min_minutes: number;
    supported: boolean;
    sleeping: boolean;
    slept_at: string | null;
    empty_since: string | null;
    /** Wake on join; null when the doorbell isn't available for this server. */
    doorbell: {
        wake_on_join: boolean;
        choice: boolean | null;
        paused_until: string | null;
        listening: boolean;
    } | null;
}

const url = (uuid: string) => `/api/client/servers/${uuid}/dacatz/sleep`;

export const useSleep = (uuid: string | undefined, enabled: boolean) =>
    useSWR<SleepState>(
        enabled && uuid ? ['dacatz:sleep', uuid] : null,
        async () => (await http.get(url(uuid as string))).data as SleepState,
        { revalidateOnFocus: true },
    );

export const updateSleep = async (
    uuid: string,
    mode: SleepMode,
    minutes: number | null,
    wakeOnJoin?: boolean,
): Promise<SleepState> =>
    (
        await http.put(url(uuid), {
            mode,
            minutes,
            ...(wakeOnJoin === undefined ? {} : { wake_on_join: wakeOnJoin }),
        })
    ).data as SleepState;
