import { Gift } from 'lucide-react';
import VisitorDialog from './VisitorDialog';

export default function VoucherModal({ isOpen, onClose }) {
    return (
        <VisitorDialog
            isOpen={isOpen}
            onClose={onClose}
            title="Reward dan voucher"
            eyebrow="Informasi program"
            maxWidth="md"
            closeLabel="Tutup informasi reward"
        >
            <div className="space-y-4 p-5 sm:p-6">
                <div className="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-amber-950">
                    <Gift aria-hidden="true" className="mt-0.5 h-5 w-5 shrink-0" />
                    <p className="text-sm leading-relaxed">
                        Program reward, saldo poin, dan penukaran voucher belum tersedia. Tidak ada saldo atau reward yang dapat diklaim saat ini.
                    </p>
                </div>
                <button type="button" onClick={onClose} className="min-h-11 rounded-xl bg-[#56311F] px-4 text-sm font-bold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">Tutup</button>
            </div>
        </VisitorDialog>
    );
}
