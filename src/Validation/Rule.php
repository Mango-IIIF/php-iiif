<?php

declare(strict_types=1);

namespace Pcw\Iiif\Presentation\Validation;

use Pcw\Iiif\Presentation\Model\Resource;

/**
 * A custom validation rule, run on every resource the Validator visits.
 */
interface Rule
{
    /**
     * @param string $path location of $resource in the tree ("" for the root)
     *
     * @return iterable<Violation>
     */
    public function check(Resource $resource, string $path): iterable;
}
