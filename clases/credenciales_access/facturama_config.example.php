<?php

class FacturamaConfig
{
    public static function get()
    {
        return array(
            'environment' => 'sandbox',
            'username' => 'REPLACE_WITH_FACTURAMA_USER',
            'password' => 'REPLACE_WITH_FACTURAMA_PASSWORD',
            'expedition_place' => '00000',
            'internal_folio_prefix' => 'B'
        );
    }
}
