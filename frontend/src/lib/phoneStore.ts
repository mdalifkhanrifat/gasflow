// What this device keeps itself, in IndexedDB: values under a key in a few
// named stores. Everything rejects when the browser has no storage or no
// room; the caller decides whether that matters.
export type StoreName = 'who' | 'rounds' | 'unsent';

const stores: StoreName[] = ['who', 'rounds', 'unsent'];
let opened: Promise<IDBDatabase> | undefined;

function open(): Promise<IDBDatabase> {
    opened ??= new Promise<IDBDatabase>((resolve, reject) => {
        const request = indexedDB.open('gasflow', 1);
        request.onupgradeneeded = () =>
            stores.forEach((name) => request.result.createObjectStore(name));
        request.onsuccess = () => {
            const database = request.result;
            // Closed by the browser, or for a newer version in another tab.
            database.onclose = () => (opened = undefined);
            database.onversionchange = () => {
                database.close();
                opened = undefined;
            };
            resolve(database);
        };
        request.onerror = () =>
            reject(request.error ?? new Error('No storage'));
    }).catch((error: unknown) => {
        opened = undefined;
        throw error;
    });
    return opened;
}

// Resolves once it is written, not only asked for.
async function write(
    name: StoreName,
    change: (store: IDBObjectStore) => void,
): Promise<void> {
    const database = await open();
    await new Promise<void>((resolve, reject) => {
        const transaction = database.transaction(name, 'readwrite', {
            durability: 'strict',
        });
        transaction.oncomplete = () => resolve();
        transaction.onabort = () =>
            reject(transaction.error ?? new Error('Not stored'));
        change(transaction.objectStore(name));
    });
}

async function read<T>(
    name: StoreName,
    ask: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    const database = await open();
    return await new Promise<T>((resolve, reject) => {
        const request = ask(database.transaction(name).objectStore(name));
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error ?? new Error('Not read'));
    });
}

export const kept = <T>(name: StoreName, key: string) =>
    read(name, (store) => store.get(key) as IDBRequest<T | undefined>);

export const allKept = <T>(name: StoreName) =>
    read(name, (store) => store.getAll() as IDBRequest<T[]>);

// In the place of another value, both in one step: never none of them.
export const keep = (
    name: StoreName,
    key: string,
    value: unknown,
    insteadOf?: string,
) =>
    write(name, (store) => {
        if (insteadOf !== undefined && insteadOf !== key) {
            store.delete(insteadOf);
        }
        store.put(value, key);
    });

// In its own place only while it is still there; false when it is not.
export async function replace(
    name: StoreName,
    key: string,
    value: unknown,
): Promise<boolean> {
    let there = false;
    await write(name, (store) => {
        const found = store.getKey(key);
        found.onsuccess = () => {
            there = found.result !== undefined;
            if (there) {
                store.put(value, key);
            }
        };
    });
    return there;
}

export const drop = (name: StoreName, key: string) =>
    write(name, (store) => void store.delete(key));

export const dropAll = (name: StoreName) =>
    write(name, (store) => void store.clear());
