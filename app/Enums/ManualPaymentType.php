<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ManualPaymentType: string implements HasLabel
{
    case BankTransfer = 'bank_transfer';
    case InternationalWire = 'international_wire';
    case PayId = 'pay_id';
    case MobileWallet = 'mobile_wallet';
    case Cheque = 'cheque';
    case Cash = 'cash';
    case Remittance = 'remittance';

    public function getLabel(): string
    {
        return match ($this) {
            self::BankTransfer => 'Direct bank transfer',
            self::InternationalWire => 'International wire transfer',
            self::PayId => 'PayID',
            self::MobileWallet => 'Mobile wallet (Fonepay, eSewa, Khalti)',
            self::Cheque => 'Cheque deposit',
            self::Cash => 'Cash deposit / pay at office',
            self::Remittance => 'Remittance (Wise, Western Union, other)',
        };
    }

    /**
     * The rows a new method of this type usually needs; staff fill in the values and may add,
     * rename or remove any of them.
     *
     * @return list<string>
     */
    public function suggestedFields(): array
    {
        return match ($this) {
            self::BankTransfer => ['Bank name', 'Branch', 'Account name', 'Account number', 'BSB / branch code'],
            self::InternationalWire => ['Bank name', 'Account name', 'Account number / IBAN', 'SWIFT / BIC', 'Bank address', 'Intermediary bank'],
            self::PayId => ['PayID', 'Registered name'],
            self::MobileWallet => ['Wallet', 'Wallet ID', 'Registered name'],
            self::Cheque => ['Make cheques payable to', 'Deposit or postal address'],
            self::Cash => ['Location', 'Opening hours'],
            self::Remittance => ['Service', 'Recipient name', 'Recipient details'],
        };
    }
}
