<?php

declare(strict_types=1);

namespace App\ViewModels\Bonus;

use App\Support\Html\SafeHtml;
use Illuminate\Contracts\View\View as ViewContract;

/**
 * The bonus exchange (shop) table of the mybonus page — replaces the
 * ob_start/echo block in `BonusPageService::buildShopTable()`.
 *
 * `msg` is trusted markup: the `vip` success message embeds
 * `UserClass::name()` output which is already HTML.
 */
final readonly class BonusShopViewModel
{
    /**
     * @param  list<BonusShopItem>  $items
     */
    public function __construct(
        public string $sitename,
        public SafeHtml $msg,
        public string $bonus,
        public float $balance,
        public string $lockText,
        public array $items,
    ) {}

    /**
     * @return array<string, string>
     */
    public function groupLabels(): array
    {
        return [
            'upload' => __('mybonus.group_upload'),
            'download' => __('mybonus.group_download'),
            'invites' => __('mybonus.group_invites'),
            'profile' => __('mybonus.group_profile'),
            'gifts' => __('mybonus.group_gifts'),
        ];
    }

    /**
     * Non-empty groups in display order. `description` is set when every
     * item of a multi-item group has the same one: the section shows it
     * once instead of repeating it in each card.
     *
     * @return list<array{group: string, label: string, description: SafeHtml|ViewContract|null, items: non-empty-list<BonusShopItem>}>
     */
    public function sections(): array
    {
        $sections = [];
        foreach ($this->groupLabels() as $group => $label) {
            $items = array_values(array_filter(
                $this->items,
                static fn (BonusShopItem $item): bool => $item->group === $group,
            ));
            if ($items !== []) {
                $sections[] = [
                    'group' => $group,
                    'label' => $label,
                    'description' => $this->sharedDescription($items),
                    'items' => $items,
                ];
            }
        }

        return $sections;
    }

    /**
     * @param  non-empty-list<BonusShopItem>  $items
     */
    private function sharedDescription(array $items): SafeHtml|ViewContract|null
    {
        if (count($items) < 2) {
            return null;
        }

        $html = array_unique(array_map(
            static fn (BonusShopItem $item): string => $item->description instanceof ViewContract
                ? $item->description->render()
                : $item->description->toHtml(),
            $items,
        ));

        return count($html) === 1 && trim($html[0]) !== '' ? $items[0]->description : null;
    }
}
