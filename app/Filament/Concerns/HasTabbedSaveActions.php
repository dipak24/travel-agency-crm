<?php

namespace App\Filament\Concerns;

use App\Filament\Forms\Components\FormTabs;
use Filament\Actions\Action;

/**
 * The buttons of a create/edit page whose form uses FormTabs. Every tab has "Save & exit"; all but
 * the last also have "Save & continue", and the last has "Save & create another" instead.
 *
 * All of them go through the page's own create()/save(), so authorization and validation are
 * Filament's. "Save & continue" reopens the saved record on the next tab, so it can't create a
 * second one. A page sends "Save & exit" elsewhere than the list by overriding getExitUrl().
 */
trait HasTabbedSaveActions
{
    protected ?string $continueToTab = null;

    protected bool $startsNewRecord = false;

    /**
     * @param  ?string  $currentTab  The tab open in the browser; the first tab when null.
     */
    public function saveAndContinue(?string $currentTab = null): void
    {
        $tabs = $this->getFormTabIds();
        $next = (int) array_search($currentTab, $tabs, true) + 1;

        $this->continueToTab = $tabs[min($next, count($tabs) - 1)];

        $this->saveRecord();
    }

    public function saveAndCreateAnother(): void
    {
        abort_unless(static::getResource()::canCreate(), 403);

        $this->startsNewRecord = true;

        $this->saveRecord();
    }

    /**
     * Replaces Filament's own "Create & create another" with the button on the last tab.
     */
    public function canCreateAnother(): bool
    {
        return false;
    }

    public function hasDatabaseTransactions(): bool
    {
        return true;
    }

    protected function getFormActions(): array
    {
        $actions = parent::getFormActions();
        // Filament's submit button (also Ctrl+S and Enter) already saves and leaves the form.
        $exit = array_shift($actions)->label('Save & exit');

        return [
            Action::make('saveAndContinue')
                ->label('Save & continue')
                ->alpineClickHandler('$wire.saveAndContinue($store.formTab)')
                ->extraAttributes(fn (): array => [
                    'x-show' => '$store.formTab !== '.$this->lastFormTabJs(),
                    'wire:loading.attr' => 'disabled',
                ]),
            $exit,
            Action::make('saveAndCreateAnother')
                ->label('Save & create another')
                ->color('gray')
                ->action('saveAndCreateAnother')
                ->visible(fn (): bool => static::getResource()::canCreate())
                ->extraAttributes(fn (): array => [
                    'x-show' => '$store.formTab === '.$this->lastFormTabJs(),
                    'x-cloak' => true,
                ]),
            ...$actions,
        ];
    }

    protected function getRedirectUrl(): string
    {
        $resource = static::getResource();

        return match (true) {
            $this->continueToTab !== null => $resource::getUrl('edit', ['record' => $this->getRecord(), 'tab' => $this->continueToTab]),
            $this->startsNewRecord => $resource::getUrl('create'),
            default => $this->getExitUrl(),
        };
    }

    protected function getExitUrl(): string
    {
        return static::getResource()::getUrl('index');
    }

    private function saveRecord(): void
    {
        method_exists($this, 'create') ? $this->create() : $this->save();
    }

    /**
     * @return list<string>
     */
    private function getFormTabIds(): array
    {
        /** @var FormTabs $tabs */
        $tabs = $this->form->getComponent(fn (mixed $component): bool => $component instanceof FormTabs);

        return $tabs->getTabIds();
    }

    private function lastFormTabJs(): string
    {
        $tabs = $this->getFormTabIds();

        return "'".end($tabs)."'";
    }
}
