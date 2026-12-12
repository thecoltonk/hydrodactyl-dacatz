import useSWR from 'swr';

import http from '@/api/http';
import { useAccountExtension } from '@/lib/dacatz/extensions';

export interface DiscordLinkInfo {
    /** Bot is on and OAuth is configured. */
    available: boolean;
    linked: boolean;
    username: string | null;
    invite_url: string | null;
    /** New accounts are invited by Discord DM instead of email. */
    invites?: boolean;
}

/** Skipped when Wisard is switched off (Admin → Extensions). */
export const useDiscordLink = () =>
    useSWR<DiscordLinkInfo>(
        useAccountExtension('wisard') ? 'account:discord' : null,
        async () => {
            const { data } = await http.get('/api/client/account/discord');
            return data as DiscordLinkInfo;
        },
        { revalidateOnFocus: false },
    );

export const unlinkDiscord = async (): Promise<void> => {
    await http.delete('/api/client/account/discord');
};
