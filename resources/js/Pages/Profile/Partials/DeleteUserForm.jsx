import DangerButton from '@/Components/DangerButton';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import { useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { AlertTriangle } from 'lucide-react';

export default function DeleteUserForm({ className = '' }) {
    const [confirmingUserDeletion, setConfirmingUserDeletion] = useState(false);
    const passwordInput = useRef();

    const {
        data,
        setData,
        delete: destroy,
        processing,
        reset,
        errors,
        clearErrors,
    } = useForm({
        password: '',
    });

    const confirmUserDeletion = () => {
        setConfirmingUserDeletion(true);
    };

    const deleteUser = (e) => {
        e.preventDefault();

        destroy(route('profile.destroy'), {
            preserveScroll: true,
            onSuccess: () => closeModal(),
            onError: () => passwordInput.current.focus(),
            onFinish: () => reset(),
        });
    };

    const closeModal = () => {
        setConfirmingUserDeletion(false);

        clearErrors();
        reset();
    };

    return (
        <section className={`space-y-5 ${className}`}>
            <header className="space-y-2">
                <div className="flex items-center gap-2">
                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-rose-50 text-rose-700 dark:bg-rose-950/40 dark:text-rose-300">
                        <AlertTriangle className="h-4 w-4" />
                    </span>
                    <h2 className="text-base font-bold text-stone-900 dark:text-stone-100">
                        Hapus Akun
                    </h2>
                </div>

                <p className="max-w-3xl text-xs leading-relaxed text-stone-500 dark:text-stone-400">
                    Penghapusan akun bersifat permanen. Profil dan data akun Anda akan dihapus setelah kata sandi dikonfirmasi.
                </p>
            </header>

            <DangerButton
                onClick={confirmUserDeletion}
                className="!rounded-xl !px-4 !py-2.5 !normal-case !tracking-normal"
            >
                Hapus akun
            </DangerButton>

            <Modal show={confirmingUserDeletion} onClose={closeModal}>
                <form onSubmit={deleteUser} className="p-6">
                    <h2 className="text-lg font-bold text-stone-900">
                        Yakin ingin menghapus akun?
                    </h2>

                    <p className="mt-1 text-sm leading-relaxed text-stone-600">
                        Tindakan ini tidak dapat dibatalkan. Masukkan kata sandi untuk mengonfirmasi penghapusan akun.
                    </p>

                    <div className="mt-6">
                        <InputLabel
                            htmlFor="password"
                            value="Kata sandi"
                            className="sr-only"
                        />

                        <TextInput
                            id="password"
                            type="password"
                            name="password"
                            ref={passwordInput}
                            value={data.password}
                            onChange={(e) =>
                                setData('password', e.target.value)
                            }
                            className="mt-1 block w-full"
                            isFocused
                            placeholder="Masukkan kata sandi"
                        />

                        <InputError
                            message={errors.password}
                            className="mt-2"
                        />
                    </div>

                    <div className="mt-6 flex justify-end">
                        <SecondaryButton onClick={closeModal}>
                            Batal
                        </SecondaryButton>

                        <DangerButton
                            className="ms-3 !rounded-xl !normal-case !tracking-normal"
                            disabled={processing}
                        >
                            {processing ? 'Menghapus...' : 'Hapus akun'}
                        </DangerButton>
                    </div>
                </form>
            </Modal>
        </section>
    );
}
