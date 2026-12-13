import { ServerContext } from '@/state/server';
import { useStoreState } from '@/state/hooks';

/** Da Catz additions that Admin → Extensions can switch off. */
export type ExtensionKey =
    | 'players'
    | 'modpacks'
    | 'plans'
    | 'cord'
    | 'wisard'
    | 'box_guard'
    | 'auto_optimize'
    | 'auto_sleep'
    | 'doorbell'
    | 'minecraft_versions';

/** Whether the signed-in user's account has this addition. */
export const useAccountExtension = (key: ExtensionKey): boolean =>
    useStoreState((state) => (state.user.data?.extensions ?? []).includes(key));

/** Whether the server being viewed has this addition (the owner's plan decides). */
export const useServerExtension = (key: ExtensionKey): boolean =>
    ServerContext.useStoreState((state) => (state.server.data?.extensions ?? []).includes(key));

export const hasExtension = (list: string[] | undefined, key: ExtensionKey | undefined): boolean =>
    key === undefined || (list ?? []).includes(key);
