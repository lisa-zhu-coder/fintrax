<?php

/**
 * Catálogo de proveedores para leer facturas.
 * Los identificadores son los de la API de cada proveedor (diciembre 2026).
 * Al publicar un modelo nuevo, se añade aquí para que aparezca en Conexión IA.
 */
return [
    'timeout' => 90,
    'anthropic_version' => '2026-10-21',

    'providers' => [
        'openai' => [
            'label' => 'OpenAI',
            'default_model' => 'gpt-6.1-terra',
            'models' => [
                'gpt-6.2-astra' => 'GPT-6.2 Astra — el más capaz',
                'gpt-6.2-sol' => 'GPT-6.2 Sol — equilibrio',
                'gpt-6.1-terra' => 'GPT-6.1 Terra — lectura visual, recomendado para facturas',
                'gpt-6-luna' => 'GPT-6 Luna — el más económico',
            ],
        ],
        'anthropic' => [
            'label' => 'Anthropic',
            'default_model' => 'claude-haiku-5-5',
            'models' => [
                'claude-fable-5-2' => 'Claude Fable 5.2 — razonamiento exigente',
                'claude-opus-5-5' => 'Claude Opus 5.5 — el más preciso',
                'claude-sonnet-5-5' => 'Claude Sonnet 5.5 — equilibrio',
                'claude-haiku-5-5' => 'Claude Haiku 5.5 — extracción rápida, recomendado para facturas',
            ],
        ],
    ],
];
