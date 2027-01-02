import { ref } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';

export interface RecordWriteOptions {
    method?: 'POST' | 'PUT' | 'DELETE';
    // Gets a refusal with field errors back to show beside a form's fields,
    // instead of the toast.
    onInvalid?: (error: ApiValidationError) => void;
}

// A write whose answer is one record (read by `parse`), handed to `changed`
// with a toast saying what was done; a refusal shows the server's reason (in
// the user's language) as a toast, unless the caller takes the field errors.
// Resolves to the record, or null.
export function useRecordWrite<T>(
    parse: (payload: unknown) => T,
    changed: (record: T) => void,
) {
    const { t } = useLocale();
    const { notify } = useToast();
    const busy = ref(false);

    async function write(
        path: string,
        data: object,
        done: string,
        options: RecordWriteOptions = {},
    ): Promise<T | null> {
        busy.value = true;
        try {
            const record = parse(
                await writeJson(path, data, options.method ?? 'PUT'),
            );
            changed(record);
            notify(done);
            return record;
        } catch (error) {
            if (error instanceof ApiValidationError && options.onInvalid) {
                options.onInvalid(error);
            } else {
                notify(
                    (error instanceof ApiValidationError &&
                        error.firstMessage) ||
                        t('module.save_failed'),
                    'danger',
                );
            }
            return null;
        } finally {
            busy.value = false;
        }
    }

    return { busy, write };
}
