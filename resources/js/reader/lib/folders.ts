import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';
import { ApiError, createFolder } from '../api/client';
import { useSyncStore } from '../stores/sync';

/**
 * Asks for a name and creates the folder (online only), then syncs so the
 * drawer shows it. Returns the new folder's id, or null when cancelled or
 * failed.
 */
export async function promptNewFolder(): Promise<number | null> {
    const name = window.prompt(trans('Name of the new folder'))?.trim();

    if (!name) {
        return null;
    }

    try {
        const folder = await createFolder(name);
        await useSyncStore().sync();

        return folder.id;
    } catch (error) {
        toast.error(
            error instanceof ApiError && error.status === 422
                ? trans('A folder with this name already exists.')
                : trans('The change could not be saved.'),
        );

        return null;
    }
}
