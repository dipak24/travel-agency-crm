<?php

namespace App\Filament\Forms\Components;

use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * The tabs of a create/edit form. Each tab has a fixed id (used in the "tab" query string), and the
 * open one is published to the browser as $store.formTab so the page's save buttons can follow it.
 * Pages add those buttons with App\Filament\Concerns\HasTabbedSaveActions.
 */
class FormTabs extends Tabs
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->persistTabInQueryString()
            ->columnSpanFull()
            ->extraAlpineAttributes(['x-effect' => "Alpine.store('formTab', tab)"]);
    }

    public static function tab(string $id, string $label): Tab
    {
        return Tab::make($label)->id($id)->key($id, isInheritable: false);
    }

    /**
     * @return list<string>
     */
    public function getTabIds(): array
    {
        return array_values(array_map(
            fn (Tab $tab): string => (string) $tab->getKey(isAbsolute: false),
            $this->getChildSchema()->getComponents(),
        ));
    }
}
