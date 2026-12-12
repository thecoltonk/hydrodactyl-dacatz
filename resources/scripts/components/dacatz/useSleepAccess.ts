import { useStoreState } from 'easy-peasy';

import { useServerExtension } from '@/lib/dacatz/extensions';

import { ServerContext } from '@/state/server';

/** Auto-sleep is shown to owners and admins of Minecraft Java servers when the addition is on. */
export const useSleepAccess = (): boolean => {
    const isOwner = ServerContext.useStoreState((state) => state.server.data?.isOwner);
    const eggFeatures = ServerContext.useStoreState((state) => state.server.data?.eggFeatures) ?? [];
    const rootAdmin = useStoreState((state) => state.user.data?.rootAdmin);
    const has = useServerExtension('auto_sleep');

    return has && eggFeatures.includes('eula') && Boolean(isOwner || rootAdmin);
};
