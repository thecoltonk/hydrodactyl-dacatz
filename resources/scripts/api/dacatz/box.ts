import useSWR from 'swr';

import http from '@/api/http';
import { useAccountExtension } from '@/lib/dacatz/extensions';

/** Room left on a machine (box guard). Memory in MiB, CPU in percent (null = unknown). */
export interface BoxFree {
    memory: number;
    cpu: number | null;
    cap_memory: number;
    cap_cpu: number | null;
}

/** Room on this server's machine, not counting the server itself. */
export const useServerBox = (uuid: string, enabled = true) => {
    const guard = useAccountExtension('box_guard');
    return useSWR<BoxFree | null>(
        guard && enabled ? ['dacatz:box', uuid] : null,
        async () => {
            const { data } = await http.get(`/api/client/servers/${uuid}/dacatz/box`);
            return (data?.box ?? null) as BoxFree | null;
        },
        { revalidateOnFocus: false },
    );
};
