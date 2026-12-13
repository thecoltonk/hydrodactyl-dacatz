import useSWR from 'swr';

import http from '@/api/http';

export interface MinecraftVersion {
    id: string;
    type: 'release' | 'snapshot';
}

export interface MinecraftVersionList {
    loader: string | null;
    versions: MinecraftVersion[];
    /** What "latest" means right now (newest release). */
    latest: string | null;
}

/** What the panel detects a server runs, and whether its owner can change it here. */
export interface ServerMinecraft {
    loader: string | null;
    version: string | null;
    /** log | files | variable | latest */
    source: string | null;
    /** True when nothing on the server said which version it runs and "latest" was resolved. */
    guessed: boolean;
    detail: string | null;
    variable: { name: string; value: string; editable: boolean } | null;
    /** The version picker (Admin → Extensions) is on for this server. */
    picker: boolean;
}

const url = (uuid: string) => `/api/client/servers/${uuid}/dacatz/minecraft`;

export const useServerMinecraft = (uuid: string | undefined) =>
    useSWR<ServerMinecraft>(
        uuid ? ['dacatz:minecraft', uuid] : null,
        async () => (await http.get(url(uuid as string))).data as ServerMinecraft,
        { revalidateOnFocus: false },
    );

export const getServerMinecraftVersions = async (uuid: string, snapshots: boolean): Promise<MinecraftVersionList> =>
    (await http.get(`${url(uuid)}/versions`, { params: { snapshots: snapshots ? 1 : 0 } })).data;

export const setServerMinecraftVersion = async (
    uuid: string,
    body: { version: string; reinstall: boolean; confirm_downgrade?: boolean },
): Promise<ServerMinecraft> => (await http.put(url(uuid), body)).data as ServerMinecraft;

export const getPlanMinecraftVersions = async (eggId: number, snapshots: boolean): Promise<MinecraftVersionList> =>
    (
        await http.get('/api/client/account/plan/minecraft-versions', {
            params: { egg_id: eggId, snapshots: snapshots ? 1 : 0 },
        })
    ).data;

/**
 * Compare Minecraft version ids like the panel does: negative when a is older.
 * Weekly snapshots ("25w14a") can't be placed and compare as equal.
 */
export const compareVersions = (a: string, b: string): number => {
    const parse = (v: string): [number[], number] | null => {
        const m = /^(\d+(?:\.\d+)*)(?:-(?:pre|rc|snapshot)-?(\d+))?$/i.exec(v);
        if (!m) return null;
        const parts = m[1]!.split('.').map(Number);
        while (parts.length < 3) parts.push(0);
        return [parts, m[2] !== undefined ? Number(m[2]) : Number.MAX_SAFE_INTEGER];
    };
    const x = parse(a);
    const y = parse(b);
    if (!x || !y) return 0;
    for (let i = 0; i < 3; i++) {
        if (x[0][i] !== y[0][i]) return x[0][i]! - y[0][i]!;
    }
    return Math.sign(x[1] - y[1]);
};
