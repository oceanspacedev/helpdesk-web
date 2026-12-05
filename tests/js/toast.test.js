// Uji store toast (resources/js/support/toast.js): `npm run test:js`.
import assert from 'node:assert/strict';
import { afterEach, describe, test } from 'node:test';
import { useToast } from '../../resources/js/support/toast.js';

const toast = useToast();

// Ambil hanya kunci yang diuji; atribut lain (paused, remainingMs, dst.) tidak dibandingkan.
function pick(item, keys) {
    return Object.fromEntries(keys.map((key) => [key, item[key]]));
}

describe('toast store', () => {
    afterEach(() => {
        toast.clear();
    });

    test('menambahkan notifikasi success dan danger dengan atribut lengkap', () => {
        const id = toast.success({
            title: 'Laporan terkirim',
            description: 'Diteruskan ke unit BUSDEV',
            actionLabel: 'Lacak progres',
            actionUrl: 'https://od.test/track/DOK-1',
            duration: 0,
        });

        const expected = {
            id,
            color: 'success',
            title: 'Laporan terkirim',
            description: 'Diteruskan ke unit BUSDEV',
            actionLabel: 'Lacak progres',
            actionUrl: 'https://od.test/track/DOK-1',
        };
        assert.equal(toast.toasts.length, 1);
        assert.deepEqual(pick(toast.toasts[0], Object.keys(expected)), expected);

        toast.danger({ title: 'Gagal mengirim', duration: 0 });
        assert.equal(toast.toasts.length, 2);
        assert.equal(toast.toasts[1].color, 'danger');
    });

    test('deduplikasi mengganti toast lama dengan dedupeKey yang sama', () => {
        toast.success({ dedupeKey: 'ticket:1', title: 'Pertama', duration: 0 });
        toast.success({ dedupeKey: 'ticket:1', title: 'Diperbarui', duration: 0 });

        assert.equal(toast.toasts.length, 1);
        assert.equal(toast.toasts[0].title, 'Diperbarui');
    });

    test('membatasi tumpukan maksimal 3 toast dan mendukung dismiss', () => {
        const firstId = toast.info({ title: 'Satu', duration: 0 });
        const secondId = toast.info({ title: 'Dua', duration: 0 });
        toast.info({ title: 'Tiga', duration: 0 });
        toast.info({ title: 'Empat', duration: 0 });

        assert.deepEqual(toast.toasts.map((item) => item.title), ['Dua', 'Tiga', 'Empat']);
        assert.equal(toast.toasts.some((item) => item.id === firstId), false);

        toast.dismiss(secondId);
        assert.deepEqual(toast.toasts.map((item) => item.title), ['Tiga', 'Empat']);
    });

    test('pause dan resume menjaga sisa waktu tanpa menutup toast sebelum waktunya', async () => {
        const id = toast.success({ title: 'Sementara', duration: 500 });
        assert.equal(toast.toasts[0].paused, false);

        toast.pause(id);
        assert.equal(toast.toasts[0].paused, true);
        const { remainingMs } = toast.toasts[0];
        assert.ok(remainingMs >= 400, `remainingMs ${remainingMs} < 400`);

        await new Promise((resolve) => setTimeout(resolve, 60));
        assert.equal(toast.toasts.length, 1);

        toast.resume(id);
        assert.equal(toast.toasts[0].paused, false);
    });
});
