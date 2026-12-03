import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { Transition } from '@headlessui/react';
import { Link, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, UserRound } from 'lucide-react';

export default function UpdateProfileInformation({
    mustVerifyEmail,
    status,
    className = '',
}) {
    const user = usePage().props.auth.user;

    const { data, setData, patch, errors, processing, recentlySuccessful } =
        useForm({
            name: user.name,
            email: user.email,
        });

    const submit = (event) => {
        event.preventDefault();

        patch(route('profile.update'));
    };

    return (
        <section className={`space-y-5 ${className}`}>
            <header className="space-y-2">
                <div className="flex items-center gap-2">
                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-[#F6EFE6] text-[#56311F] dark:bg-stone-800 dark:text-amber-300">
                        <UserRound className="h-4 w-4" />
                    </span>
                    <h2 className="text-base font-bold text-stone-900 dark:text-stone-100">
                        Informasi Profil
                    </h2>
                </div>

                <p className="text-xs leading-relaxed text-stone-500 dark:text-stone-400">
                    Nama dan email ini digunakan untuk mengenali akun CafeFinder Anda.
                </p>
            </header>

            <form onSubmit={submit} className="space-y-5">
                <div>
                    <InputLabel htmlFor="name" value="Nama" />

                    <TextInput
                        id="name"
                        className="mt-1.5 block w-full"
                        value={data.name}
                        onChange={(e) => setData('name', e.target.value)}
                        required
                        autoComplete="name"
                    />

                    <InputError className="mt-2" message={errors.name} />
                </div>

                <div>
                    <InputLabel htmlFor="email" value="Alamat email" />

                    <TextInput
                        id="email"
                        type="email"
                        className="mt-1.5 block w-full"
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                        required
                        autoComplete="username"
                    />

                    <InputError className="mt-2" message={errors.email} />
                </div>

                {mustVerifyEmail && user.email_verified_at === null && (
                    <div className="space-y-2 rounded-2xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-950 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200">
                        <p>
                            Alamat email Anda belum diverifikasi.
                            <Link
                                href={route('verification.send')}
                                method="post"
                                as="button"
                                className="ml-1 font-bold underline underline-offset-2 hover:text-[#56311F] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#56311F] dark:hover:text-amber-100"
                            >
                                Kirim ulang email verifikasi
                            </Link>
                        </p>

                        {status === 'verification-link-sent' && (
                            <div role="status" className="font-semibold text-emerald-800 dark:text-emerald-300">
                                Link verifikasi baru telah dikirim ke email Anda.
                            </div>
                        )}
                    </div>
                )}

                <div className="flex items-center gap-4">
                    <PrimaryButton
                        disabled={processing}
                        className="!rounded-xl !bg-[#56311F] !px-5 !py-2.5 !normal-case !tracking-normal hover:!bg-[#432516] focus:!bg-[#432516] focus:!ring-[#56311F]"
                    >
                        {processing ? 'Menyimpan...' : 'Simpan profil'}
                    </PrimaryButton>

                    <Transition
                        show={recentlySuccessful}
                        enter="transition ease-in-out"
                        enterFrom="opacity-0"
                        leave="transition ease-in-out"
                        leaveTo="opacity-0"
                    >
                        <p role="status" className="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700 dark:text-emerald-300">
                            <CheckCircle2 className="h-4 w-4" />
                            Perubahan tersimpan.
                        </p>
                    </Transition>
                </div>
            </form>
        </section>
    );
}
