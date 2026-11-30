import { ref } from 'vue';
import { ApiError, readJson, writeJson } from '@/api/client';

const base = '/api/v1/auth/user';

// Turning on two-factor sign-in (Fortify, D63): a recent password, a new
// secret shown as a QR code and a key, the first code from the app, then the
// recovery codes to keep. The settings answer 423 with the reason
// `password_confirmation_required` until the password is confirmed.
export function useTwoFactorSetup() {
    const step = ref<'password' | 'scan' | 'codes'>('scan');
    const qrSvg = ref('');
    const secretKey = ref('');
    const recoveryCodes = ref<string[]>([]);

    function needsPassword(error: unknown): boolean {
        return (
            error instanceof ApiError &&
            error.status === 423 &&
            error.reason === 'password_confirmation_required'
        );
    }

    async function showSecret(): Promise<void> {
        const qr = (await readJson(`${base}/two-factor-qr-code`)) as {
            svg?: string;
        };
        const key = (await readJson(`${base}/two-factor-secret-key`)) as {
            secretKey?: string;
        };
        qrSvg.value = qr.svg ?? '';
        secretKey.value = key.secretKey ?? '';
        step.value = 'scan';
    }

    // Makes the secret (or keeps an unconfirmed one) and shows it; asks for
    // the password first when it is not recent.
    async function start(force = false): Promise<void> {
        try {
            await writeJson(
                `${base}/two-factor-authentication`,
                force ? { force: true } : {},
                'POST',
            );
            await showSecret();
        } catch (error) {
            if (needsPassword(error)) {
                step.value = 'password';
                return;
            }
            throw error;
        }
    }

    async function confirmPassword(password: string): Promise<void> {
        await writeJson(`${base}/confirm-password`, { password }, 'POST');
        await start();
    }

    async function confirmCode(code: string): Promise<void> {
        await writeJson(
            `${base}/confirmed-two-factor-authentication`,
            { code: code.replace(/\s/g, '') },
            'POST',
        );
        await loadRecoveryCodes();
    }

    async function loadRecoveryCodes(): Promise<void> {
        const codes = await readJson(`${base}/two-factor-recovery-codes`);
        recoveryCodes.value = Array.isArray(codes)
            ? codes.filter((code) => typeof code === 'string')
            : [];
        step.value = 'codes';
    }

    async function renewRecoveryCodes(): Promise<void> {
        try {
            await writeJson(`${base}/two-factor-recovery-codes`, {}, 'POST');
            await loadRecoveryCodes();
        } catch (error) {
            if (needsPassword(error)) {
                step.value = 'password';
                return;
            }
            throw error;
        }
    }

    return {
        step,
        qrSvg,
        secretKey,
        recoveryCodes,
        start,
        confirmPassword,
        confirmCode,
        loadRecoveryCodes,
        renewRecoveryCodes,
    };
}
