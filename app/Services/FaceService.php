<?php

/**
 * webtrees: online genealogy
 * Copyright (C) 2026 webtrees development team
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace Fisharebest\Webtrees\Services;

use Fisharebest\Webtrees\Enums\ExifOrientation;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Media;
use Fisharebest\Webtrees\MediaFile;

use function exif_read_data;
use function function_exists;
use function fopen;
use function fwrite;
use function getimagesizefromstring;
use function in_array;
use function preg_match;
use function preg_replace;
use function rewind;
use function round;
use function strtoupper;

/**
 * Mark individuals on images.
 *
 * We use the GEDCOM 7 structure INDI:OBJE:CROP.  This gives the position in pixels of the original image.
 */
class FaceService
{
    public function __construct(
        private readonly LinkedRecordService $linked_record_service,
    ) {
    }

    /**
     * The width and height, after a photo from a phone or camera was turned to its correct position.
     *
     * @return array{int,int}|null
     */
    public function dimensions(MediaFile $media_file): array|null
    {
        if ($media_file->isExternal() || !$media_file->isImage() || !$media_file->fileExists()) {
            return null;
        }

        $content = $media_file->fileContents();
        $info    = @getimagesizefromstring($content);

        if ($info === false || $info[0] === 0 || $info[1] === 0) {
            return null;
        }

        $turned = [
            ExifOrientation::Transpose->value,
            ExifOrientation::Rotate90Clockwise->value,
            ExifOrientation::Transverse->value,
            ExifOrientation::Rotate90CounterClockwise->value,
        ];

        return in_array($this->orientation($content), $turned, true) ? [$info[1], $info[0]] : [$info[0], $info[1]];
    }

    /**
     * @param array{int,int} $dimensions
     *
     * @return list<object{individual:Individual,left:float,top:float,width:float,height:float}> as a percentage of the image
     */
    public function faces(Media $media, array $dimensions): array
    {
        $faces = [];

        foreach ($this->linked_record_service->linkedIndividuals($media) as $individual) {
            $crop = $this->link($individual, $media)?->gedcom() ?? '';
            $face = [];

            foreach (['left' => 0, 'top' => 1, 'width' => 0, 'height' => 1] as $name => $axis) {
                if (preg_match('/\n2 CROP(?:\n[3-9].*)*\n3 ' . strtoupper($name) . ' (\d+)/', $crop, $match) === 1) {
                    $face[$name] = 100.0 * (int) $match[1] / $dimensions[$axis];
                }
            }

            // All of them are optional, but we need a frame.
            if (isset($face['width'], $face['height'])) {
                $faces[] = (object) ($face + ['individual' => $individual, 'left' => 0.0, 'top' => 0.0]);
            }
        }

        return $faces;
    }

    /**
     * @param array{int,int} $dimensions
     * @param float          $left       as a fraction of the image, like the other values
     */
    public function mark(Individual $individual, Media $media, array $dimensions, float $left, float $top, float $width, float $height): void
    {
        $this->update($individual, $media, '1 OBJE @' . $media->xref() . '@', "\n2 CROP" .
            "\n3 TOP " . (int) round($top * $dimensions[1]) .
            "\n3 LEFT " . (int) round($left * $dimensions[0]) .
            "\n3 HEIGHT " . (int) round($height * $dimensions[1]) .
            "\n3 WIDTH " . (int) round($width * $dimensions[0]));
    }

    /**
     * Remove the frame, but not the link to the media object.
     */
    public function unmark(Individual $individual, Media $media): void
    {
        if ($this->link($individual, $media) !== null) {
            $this->update($individual, $media, '', '');
        }
    }

    private function update(Individual $individual, Media $media, string $new_link, string $crop): void
    {
        $fact = $this->link($individual, $media);

        if ($fact === null) {
            $individual->createFact($new_link . $crop, true);
        } else {
            $individual->updateFact($fact->id(), preg_replace('/\n2 CROP.*(?:\n[3-9].*)*/', '', $fact->gedcom()) . $crop, true);
        }
    }

    private function link(Individual $individual, Media $media): Fact|null
    {
        return $individual->facts(['OBJE'])
            ->first(static fn (Fact $fact): bool => !$fact->isPendingDeletion() && $fact->target()?->xref() === $media->xref());
    }

    private function orientation(string $content): int
    {
        $stream = fopen('php://temp', 'r+b');

        if ($stream === false || !function_exists('exif_read_data')) {
            return ExifOrientation::Normal->value;
        }

        fwrite($stream, $content);
        rewind($stream);

        // This gives a warning if there is no metadata.
        $metadata = @exif_read_data($stream, 'IFD0');

        return (int) ($metadata['Orientation'] ?? ExifOrientation::Normal->value);
    }
}
