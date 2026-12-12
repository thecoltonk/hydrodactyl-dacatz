import useSWR from 'swr';

import http from '@/api/http';

export type OptimizeStatus =
    | 'pending'
    | 'running'
    | 'awaiting_boot'
    | 'done'
    | 'rolled_back'
    | 'failed'
    | 'skipped'
    | 'undone';

export interface OptimizeState {
    enabled: boolean;
    status: OptimizeStatus | null;
    trigger: string | null;
    loader: string | null;
    minecraft: string | null;
    added: { title: string; file: string }[];
    skipped: { slug: string; title: string; reason: string }[];
    changes: {
        jvm_heap_mb?: number;
        simulation_distance?: number;
        paper?: string | string[];
        pregen?: { radius: number; state: 'queued' | 'started' | 'failed' };
    };
    jvm_tuned: boolean;
    notice: string | null;
    notice_dismissed: boolean;
    optimized_at: string | null;
}

const url = (uuid: string) => `/api/client/servers/${uuid}/dacatz/optimize`;

export const useOptimize = (uuid: string | undefined, enabled: boolean) =>
    useSWR<OptimizeState>(
        enabled && uuid ? ['dacatz:optimize', uuid] : null,
        async () => (await http.get(url(uuid as string))).data as OptimizeState,
        {
            revalidateOnFocus: false,
            refreshInterval: (data) => (data && (data.status === 'pending' || data.status === 'running') ? 5000 : 0),
        },
    );

export const setOptimizeEnabled = async (uuid: string, enabled: boolean): Promise<OptimizeState> =>
    (await http.put(url(uuid), { enabled })).data as OptimizeState;

export const optimizeAction = async (uuid: string, action: 'run' | 'undo' | 'dismiss'): Promise<OptimizeState> =>
    (await http.post(`${url(uuid)}/${action}`)).data as OptimizeState;
