import { toast } from 'sonner';

import http, { httpErrorToHuman } from '@/api/http';
import { getGlobalDaemonType } from '@/api/server/getServer';

type PowerSignal = 'start' | 'stop' | 'restart' | 'kill';

interface SocketLike {
    send: (event: string, payload?: string | string[]) => void;
}

/**
 * Sends a power action. Start and restart go through the panel's power
 * endpoint, which checks plan limits and node capacity before Wings acts (the
 * websocket token leaves those permissions out when the checks apply). Stop
 * and kill keep using the websocket.
 *
 * Shows the panel's reason as a toast when a start is refused, and resolves
 * to whether the action was sent.
 */
export const sendPowerAction = async (
    uuid: string | undefined,
    action: PowerSignal,
    instance: SocketLike | null | undefined,
): Promise<boolean> => {
    if (action === 'stop' || action === 'kill') {
        if (!instance) return false;
        instance.send('set state', action);
        return true;
    }
    if (!uuid) return false;

    try {
        await http.post(`/api/client/servers/${getGlobalDaemonType() ?? 'wings'}/${uuid}/power`, { signal: action });
        return true;
    } catch (error) {
        toast.error(httpErrorToHuman(error as Parameters<typeof httpErrorToHuman>[0]));
        return false;
    }
};
