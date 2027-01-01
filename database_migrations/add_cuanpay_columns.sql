-- Gateway QRIS pay.proservice.my.id: data pembayaran per deposit.
-- Otomatis dijalankan oleh depo_ensure_schema() (lib/deposit_admin.php) bila kolom belum ada.
ALTER TABLE deposits
  ADD COLUMN pay_ref VARCHAR(64) DEFAULT NULL,
  ADD COLUMN pay_id VARCHAR(64) DEFAULT NULL,
  ADD COLUMN base_amount DECIMAL(15,2) DEFAULT NULL,
  ADD COLUMN qris_image VARCHAR(255) DEFAULT NULL,
  ADD UNIQUE KEY uq_pay_ref (pay_ref);
