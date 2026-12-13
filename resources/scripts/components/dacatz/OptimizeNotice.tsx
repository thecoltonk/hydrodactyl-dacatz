import { optimizeAction, useOptimize } from '@/api/dacatz/optimize';
import { Alert } from '@/components/elements/alert';

import { ServerContext } from '@/state/server';

import { useOptimizeAccess } from './useOptimizeAccess';

/** Console-page notice when auto-optimize had to roll back after a crashed first boot. */
const OptimizeNotice = () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const visible = useOptimizeAccess();
    const { data, mutate } = useOptimize(uuid, visible);

    if (!uuid || !data || data.status !== 'rolled_back' || !data.notice || data.notice_dismissed) return null;

    return (
        <Alert type={'warning'}>
            <div className='flex w-full flex-wrap items-center justify-between gap-2'>
                <span>{data.notice}</span>
                <button
                    type='button'
                    className='min-h-8 px-2 text-xs underline'
                    onClick={() => optimizeAction(uuid, 'dismiss').then((state) => mutate(state, false))}
                >
                    Dismiss
                </button>
            </div>
        </Alert>
    );
};

export default OptimizeNotice;
