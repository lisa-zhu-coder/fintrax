<?php

namespace App\Portal;

/**
 * La cuenta tiene una ficha válida en más de una empresa.
 * No es un fallo: el portal debe pedir la empresa antes de mostrar datos.
 */
class PortalCompanyChoiceRequired extends PortalIdentityException
{
    public function __construct()
    {
        parent::__construct('Elige la empresa para continuar.');
    }
}
