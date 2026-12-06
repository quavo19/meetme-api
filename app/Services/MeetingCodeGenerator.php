<?php

namespace App\Services;

class MeetingCodeGenerator
{
    public function generate(): string
    {
        $letters = '';
        for ($index = 0; $index < 9; $index++) {
            $letters .= chr(random_int(97, 122));
        }

        return substr($letters, 0, 3).'-'.substr($letters, 3, 3).'-'.substr($letters, 6, 3);
    }
}
