<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Service;

use League\CommonMark\Extension\FrontMatter\Data\FrontMatterDataParserInterface;
use League\CommonMark\Extension\FrontMatter\Exception\InvalidFrontMatterException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * YAML front matter parser that keeps dates as dates.
 *
 * CommonMark's own parser calls Yaml::parse() without flags, and Symfony then
 * turns an unquoted date like "2026-10-24" into a Unix timestamp; the header
 * block would show "1792800000" where the author wrote a date. With
 * PARSE_DATETIME the value arrives as a DateTime, and the renderer formats it.
 */
final class DatedFrontMatterParser implements FrontMatterDataParserInterface {
    public function parse(string $frontMatter): mixed {
        try {
            return Yaml::parse($frontMatter, Yaml::PARSE_DATETIME);
        } catch (ParseException $e) {
            throw InvalidFrontMatterException::wrap($e);
        }
    }
}
