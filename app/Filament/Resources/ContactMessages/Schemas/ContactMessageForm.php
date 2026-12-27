<?php

namespace App\Filament\Resources\ContactMessages\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class ContactMessageForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Gönderen')
                    ->required()
                    ->maxLength(255),
                TextInput::make('email')
                    ->label('E-posta')
                    ->email()
                    ->required()
                    ->maxLength(255),
                TextInput::make('subject')
                    ->label('Konu')
                    ->maxLength(255),
                Textarea::make('message')
                    ->label('Mesaj')
                    ->required()
                    ->columnSpanFull(),
                Toggle::make('is_read')
                    ->label('Okundu mu?')
                    ->required(),
            ]);
    }
}
