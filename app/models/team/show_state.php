<?php

function getShowStateOptions(): array
{
    return [
        'provisional' => [
            'label' => 'Provisional',
            'icon' => 'fa-circle-question',
            'color' => 'has-text-warning',
        ],
        'definitely' => [
            'label' => 'Definitely',
            'icon' => 'fa-circle-check',
            'color' => 'has-text-success',
        ],
        'canceled' => [
            'label' => 'Canceled',
            'icon' => 'fa-circle-xmark',
            'color' => 'has-text-danger',
        ],
    ];
}

function renderShowState(array $show): string
{
    $states = getShowStateOptions();
    $state = (string) ($show['state'] ?? 'provisional');
    $presentation = $states[$state] ?? $states['provisional'];

    return '<span class="' . $presentation['color'] . '"><i class="fa-solid ' . $presentation['icon'] . '" aria-hidden="true"></i> ' . $presentation['label'] . '</span>';
}
