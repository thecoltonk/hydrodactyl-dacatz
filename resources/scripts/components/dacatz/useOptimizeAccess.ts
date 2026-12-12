import { useStoreState } from 'easy-peasy';

import { useServerExtension } from '@/lib/dacatz/extensions';

import { ServerContext } from '@/state/server';

/** Auto-optimize is shown to owners and admins of Minecraft servers when the addition is on. */
export const useOptimizeAccess = (): boolean => {
    const isOwner = ServerContext.useStoreState((state) => state.server.data?.isOwner);
    const eggFeatures = ServerContext.useStoreState((state) => state.server.data?.eggFeatures) ?? [];
    const rootAdmin = useStoreState((state) => state.user.data?.rootAdmin);
    const has = useServerExtension('auto_optimize');
    const minecraft = eggFeatures.some((feature) => /^(mod|plugin)\//i.test(feature));

    return has && minecraft && Boolean(isOwner || rootAdmin);
};
