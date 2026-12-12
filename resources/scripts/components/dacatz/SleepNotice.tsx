import { useSleep } from '@/api/dacatz/sleep';
import { Alert } from '@/components/elements/alert';

import { ServerContext } from '@/state/server';

import { useSleepAccess } from './useSleepAccess';

/** Console-page note while the server is asleep: Start wakes it. */
const SleepNotice = () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const status = ServerContext.useStoreState((state) => state.status.value);
    const visible = useSleepAccess();
    const { data } = useSleep(uuid, visible);

    if (!data?.sleeping || (status !== 'offline' && status !== null)) return null;

    return (
        <Alert type={'warning'}>
            This server is asleep: nobody was online for {data.minutes} minutes. Press Start to wake it.
        </Alert>
    );
};

export default SleepNotice;
