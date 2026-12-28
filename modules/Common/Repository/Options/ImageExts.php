<?php

namespace Modules\Common\Repository\Options;

use Modules\Common\Support\Upload\Uses\Upload;

class ImageExts implements OptionInterface
{
    public function get(): array
    {
        $extensions = [];

        foreach (Upload::DEFAULT_EXTENSIONS['image'] as $value) {
            $extensions[] = [
                'label' => $value,
                'value' => $value,
            ];
        }

        return $extensions;
    }
}
