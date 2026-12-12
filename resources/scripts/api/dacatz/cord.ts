import useSWR from 'swr';

import http from '@/api/http';

export type CordStatus = 'installing' | 'active' | 'removing' | 'off' | 'failed';

export interface CordState {
    configured: boolean;
    unsupported: string | null;
    primary: boolean;
    defaults: { channel_id: string; server_name: string };
    cord: {
        enabled: boolean;
        status: CordStatus;
        error: string | null;
        channel_id: string | null;
        server_name: string | null;
        jar: string | null;
        minecraft: string | null;
        loader: string | null;
    };
}

export interface CordUpdate {
    enabled: boolean;
    channel_id: string | null;
    server_name: string | null;
}

const url = (uuid: string) => `/api/client/servers/${uuid}/dacatz/cord`;

/** Cord state for a server; polls while the bridge is being set up or removed. */
export const useCord = (uuid: string | undefined, enabled: boolean) =>
    useSWR<CordState>(
        enabled && uuid ? ['dacatz:cord', uuid] : null,
        async () => (await http.get(url(uuid as string))).data as CordState,
        {
            revalidateOnFocus: false,
            refreshInterval: (data) =>
                data && (data.cord.status === 'installing' || data.cord.status === 'removing') ? 4000 : 0,
        },
    );

export const updateCord = async (uuid: string, values: CordUpdate): Promise<CordState> =>
    (await http.put(url(uuid), values)).data as CordState;
