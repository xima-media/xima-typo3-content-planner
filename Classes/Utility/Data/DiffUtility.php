<?php

declare(strict_types=1);

/*
 * This file is part of the "xima_typo3_content_planner" TYPO3 CMS extension.
 *
 * (c) 2024-2026 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Xima\XimaTypo3ContentPlanner\Utility\Data;

use DateInterval;
use DateTime;
use Doctrine\DBAL\Exception;
use TYPO3\CMS\Core\Localization\LanguageService;
use Xima\XimaTypo3ContentPlanner\Configuration;

use function array_key_exists;
use function is_array;
use function is_int;
use function is_string;
use function sprintf;

/**
 * DiffUtility.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class DiffUtility
{
    public static function timeAgo(int $timestamp): string
    {
        $now = new DateTime();
        $storedTime = (new DateTime())->setTimestamp($timestamp);
        $interval = $now->diff($storedTime);

        if (self::isNowTimestamp($interval)) {
            return self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang.xlf:timeAgo.now');
        }

        $result = self::findFirstNonZeroTimeUnit($interval);
        if (null !== $result) {
            return $result;
        }

        return sprintf(self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang.xlf:timeAgo.seconds'), $interval->s);
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public static function checkCommendDiff(?array $data, int $actiontype): string|bool
    {
        $isReply = false;
        if (null !== $data && [] !== $data) {
            $parentUid = (int) ($data['newRecord']['parent_uid'] ?? $data['parent_uid'] ?? 0);
            $isReply = $parentUid > 0;
        }
        $prefix = $isReply ? 'history.reply.' : 'history.comment.';

        if (null !== $data && [] !== $data && array_key_exists('newRecord', $data) && array_key_exists('resolved_date', $data['newRecord'])) {
            if (0 === (int) $data['newRecord']['resolved_date']) {
                return self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:'.$prefix.$actiontype.'.unresolved');
            }

            return self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:'.$prefix.$actiontype.'.resolved');
        }

        return self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:'.$prefix.$actiontype);
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public static function checkRecordDiff(?array $data, int $actiontype): string|bool
    {
        // History rows can carry empty, truncated or partial payloads — without both sides
        // of the change there is nothing to diff.
        if (!is_array($data['oldRecord'] ?? null) || !is_array($data['newRecord'] ?? null)) {
            return false;
        }

        $diff = [];
        foreach ($data['oldRecord'] as $key => $oldValue) {
            $diffValue = self::diffRecordField($key, $actiontype, $oldValue, $data['newRecord'][$key] ?? null);
            if ($diffValue) {
                $diff[] = $diffValue;
            }
        }

        return [] !== $diff ? implode('<br/>', $diff) : false;
    }

    protected static function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }

    private static function isNowTimestamp(DateInterval $interval): bool
    {
        return 0 === $interval->s && 0 === $interval->i && 0 === $interval->h && 0 === $interval->d && 0 === $interval->m && 0 === $interval->y;
    }

    private static function findFirstNonZeroTimeUnit(DateInterval $interval): ?string
    {
        $timeUnits = [
            'y' => 'year',
            'm' => 'month',
            'd' => 'day',
            'h' => 'hour',
            'i' => 'minute',
            's' => 'second',
        ];

        foreach ($timeUnits as $unit => $label) {
            if ($interval->$unit > 0) {
                $key = $interval->$unit === 1 ? $label : $label.'s';

                return sprintf(self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang.xlf:timeAgo.'.$key), $interval->$unit);
            }
        }

        return null;
    }

    private static function diffRecordField(string $field, int $actiontype, mixed $old, mixed $new): string|bool
    {
        if ('l10n_diffsource' === $field || !self::isRenderable($old) || !self::isRenderable($new) || $old === $new) {
            return false;
        }

        return self::makeRecordDiffReadable($field, $actiontype, $old, $new);
    }

    /**
     * @phpstan-assert-if-true string|int|null $value
     */
    private static function isRenderable(mixed $value): bool
    {
        return null === $value || is_string($value) || is_int($value);
    }

    private static function makeRecordDiffReadable(string $field, int $actiontype, string|int|null $old, string|int|null $new): string|bool
    {
        if (!(bool) $old && !(bool) $new) {
            return false;
        }
        if (!(bool) $old) {
            return sprintf(self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:history.record.'.$actiontype.'.set.'.$field), self::preparePageAttributeValue($field, $new));
        }
        if (!(bool) $new) {
            return sprintf(self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:history.record.'.$actiontype.'.unset.'.$field), self::preparePageAttributeValue($field, $old));
        }
        if ($old !== $new) {
            return sprintf(self::getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:history.record.'.$actiontype.'.change.'.$field), self::preparePageAttributeValue($field, $old), self::preparePageAttributeValue($field, $new));
        }

        return false;
    }

    /**
     * @throws Exception
     */
    private static function preparePageAttributeValue(string $field, string|int $value): string|int|null
    {
        return match ($field) {
            Configuration::FIELD_STATUS => self::escape(ContentUtility::getStatus((int) $value)?->getTitle()),
            Configuration::FIELD_ASSIGNEE => ContentUtility::getBackendUsernameById((int) $value),
            default => $value,
        };
    }

    // The history text is rendered unescaped in the update widget, so values are escaped here.
    private static function escape(?string $value): ?string
    {
        return null === $value ? null : htmlspecialchars($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }
}
