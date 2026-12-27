<?php

namespace nsql\database\traits;

use PDO;

trait ParamTypeTrait
{
    /**
     * Parametre değerine uygun PDO tipini belirler
     */
    private function determine_param_type(mixed $value): int
    {
        if (is_int($value)) {
            return PDO::PARAM_INT;
        }
        if (is_bool($value)) {
            return PDO::PARAM_BOOL;
        }
        if (is_null($value)) {
            return PDO::PARAM_NULL;
        }

        return PDO::PARAM_STR;
    }
}
