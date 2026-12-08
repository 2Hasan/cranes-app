<?php

namespace App\Filament\Employee\Pages;

use App\Models\Employee;
use Filament\Auth\Pages\Login;
use Filament\Forms\Components\TextInput;

/**
 * Sign-in for the employee portal: the employee number or the email, with the password.
 */
class EmployeeLogin extends Login
{
    protected function getEmailFormComponent(): TextInput
    {
        return TextInput::make('email')
            ->label('البريد الإلكتروني أو الرقم الوظيفي')
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(array $data): array
    {
        return [
            'email' => self::resolveEmail((string) $data['email']),
            'password' => $data['password'],
        ];
    }

    /**
     * An email is used as typed. An employee number is turned into the linked account's email.
     */
    public static function resolveEmail(string $identifier): string
    {
        $identifier = trim($identifier);

        if (str_contains($identifier, '@')) {
            return $identifier;
        }

        $employee = Employee::query()->where('employee_number', $identifier)->with('user')->first();

        return $employee?->user?->email ?? $identifier;
    }
}
