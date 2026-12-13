import useSWR from 'swr';

import http from '@/api/http';
import { useAccountExtension } from '@/lib/dacatz/extensions';
import type { ModpackHit, ModpackSource, ModpackVersion } from '@/api/server/modpacks';

export interface PlanResources {
    /** MiB */
    memory: number;
    /** percent, 100 = 1 core */
    cpu: number;
    /** MiB */
    disk: number;
}

export interface PlanEgg {
    id: number;
    name: string;
    description: string;
    nest: string;
    /** Minecraft eggs, when the version picker is on: which loader's versions to offer. */
    minecraft?: { loader: string | null; variable: string } | null;
}

export type PlanLimitMode = 'allocated' | 'concurrent';

export interface UserPlanInfo {
    plan: (PlanResources & { servers: number; mode?: PlanLimitMode }) | null;
    used: PlanResources & { servers: number };
    /** Concurrent plans: RAM/CPU of the servers running right now. */
    running?: { memory: number; cpu: number; servers: number } | null;
    minimum: PlanResources;
    eggs: PlanEgg[];
    /** Box guard: room on the roomiest machine a new server could land on. */
    box?: import('@/api/dacatz/box').BoxFree | null;
    /** Whether CurseForge modpacks are available (API key set). */
    curseforge?: boolean;
}

export const getPlan = async (): Promise<UserPlanInfo> => {
    const { data } = await http.get('/api/client/account/plan');
    return data as UserPlanInfo;
};

/**
 * Shared, deduplicated plan lookup (dashboard bar, server rows, dialogs).
 * Skipped entirely when resource plans are switched off for this account.
 */
export const usePlan = () => {
    const enabled = useAccountExtension('plans');
    return useSWR<UserPlanInfo>(enabled ? 'account:plan' : null, getPlan, { revalidateOnFocus: false });
};

export const createPlanServer = async (body: {
    name: string;
    egg_id?: number;
    /** A version id or "latest" (Minecraft eggs with the version picker). */
    minecraft_version?: string;
    memory: number;
    cpu: number;
    disk: number;
    modpack?: { source: ModpackSource; project_id: string; version_id: string };
}): Promise<{ identifier: string; uuid: string; operation_id: string | null }> => {
    const { data } = await http.post('/api/client/account/plan/servers', body);
    return data;
};

export const deletePlanServer = (uuid: string, confirmName: string) =>
    http.delete(`/api/client/servers/${uuid}/self-service`, { data: { confirm_name: confirmName } });

export const isConcurrent = (info: UserPlanInfo | undefined): boolean => info?.plan?.mode === 'concurrent';

/**
 * The most one server can get, optionally giving back that server's current
 * size (when resizing it). Concurrent plans: any one server can use the whole
 * plan's RAM/CPU (what's running at once is checked on start); storage always
 * counts every server.
 */
export const remaining = (info: UserPlanInfo, giveBack?: PlanResources): PlanResources => ({
    memory: isConcurrent(info)
        ? (info.plan?.memory ?? 0)
        : Math.max(0, (info.plan?.memory ?? 0) - info.used.memory + (giveBack?.memory ?? 0)),
    cpu: isConcurrent(info)
        ? (info.plan?.cpu ?? 0)
        : Math.max(0, (info.plan?.cpu ?? 0) - info.used.cpu + (giveBack?.cpu ?? 0)),
    disk: Math.max(0, (info.plan?.disk ?? 0) - info.used.disk + (giveBack?.disk ?? 0)),
});

export const gb = (mib: number) => Math.round((mib / 1024) * 100) / 100;
export const cores = (percent: number) => Math.round(percent) / 100;

export const searchPlanModpacks = async (
    source: ModpackSource,
    query: string,
    offset = 0,
): Promise<{ hits: ModpackHit[]; total: number }> => {
    const params: Record<string, string | number> = { source, offset };
    if (query) params.query = query;
    const { data } = await http.get('/api/client/account/plan/modpacks/search', { params });
    return { hits: data?.hits ?? [], total: data?.total ?? 0 };
};

export const getPlanModpackVersions = async (source: ModpackSource, projectId: string): Promise<ModpackVersion[]> => {
    const { data } = await http.get('/api/client/account/plan/modpacks/versions', {
        params: { source, project_id: projectId },
    });
    return data?.versions ?? [];
};
