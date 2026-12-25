import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';
import { UNDO_MS } from '../sync/outbox';

/**
 * A message with an "Undo" button. Closes after exactly UNDO_MS: the toast's
 * own timer pauses while the app is in the background, but the change is
 * sent by then. Returns the function that closes it early.
 */
export function offerUndo(message: string, undo: () => void): () => void {
    // The button still reacts while the toast fades out.
    let used = false;
    const id = toast(message, {
        duration: Infinity,
        action: {
            label: trans('Undo'),
            onClick: () => {
                if (!used) {
                    used = true;
                    undo();
                }
            },
        },
        // The default is 24px high, too small for a thumb.
        actionButtonStyle: { height: '2.5rem', padding: '0 0.875rem' },
    });
    const timer = setTimeout(() => toast.dismiss(id), UNDO_MS);

    return () => {
        clearTimeout(timer);
        toast.dismiss(id);
    };
}
