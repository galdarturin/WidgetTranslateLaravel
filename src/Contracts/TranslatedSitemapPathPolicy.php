<?php

namespace Newtxt\Laravel\Contracts;

interface TranslatedSitemapPathPolicy
{
    /**
     * Return normalized source paths that may be published.
     *
     * @param  list<string>  $sourcePaths
     * @return list<string>
     */
    public function allowedSourcePaths(array $sourcePaths): array;
}
