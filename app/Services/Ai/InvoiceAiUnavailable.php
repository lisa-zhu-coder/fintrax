<?php

namespace App\Services\Ai;

/**
 * La lectura con IA no está disponible. El mensaje es apto para mostrarlo
 * a quien sube la factura: no incluye la clave, el documento ni la respuesta del proveedor.
 */
class InvoiceAiUnavailable extends \RuntimeException {}
