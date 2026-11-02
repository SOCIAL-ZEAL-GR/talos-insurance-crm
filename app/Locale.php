<?php
declare(strict_types=1);
namespace Talos;

function validTimezone(string $zone): string
{
    if (!in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
        throw new \DomainException('Επίλεξε έγκυρη ζώνη ώρας.');
    }
    return $zone;
}
function timezoneForScope(string $scope): string
{
    $local = setting('localization', $scope, []);
    $platform = $scope === 'platform' ? [] : setting('localization', 'platform', []);
    $zone = $local['timezone'] ?? $platform['timezone'] ?? 'Europe/Athens';
    return in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'Europe/Athens';
}
function uiDate(?string $value): string
{
    if (!$value) return '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return $value;
    return $m[3].'/'.$m[2].'/'.$m[1];
}
function uiDateTime(?string $value, ?string $zone = null): string
{
    if (!$value) return '';
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d H:i:s') !== $value) return $value;
    return $date->setTimezone(new \DateTimeZone($zone ?? date_default_timezone_get()))->format('d/m/Y H:i');
}
function uiTemporalValue(mixed $value, ?string $zone = null): mixed
{
    if (!is_string($value)) return $value;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return uiDate($value);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?: UTC)?$/D', $value)) return uiDateTime(str_replace(' UTC','',$value), $zone);
    return $value;
}
function uiDateField(string $name, string $label, mixed $value, bool $required): string
{
    return '<div class="tl-field date-field"><label class="date-caption" for="'.e($name).'">'.e($label).'</label><div class="date-control"><input type="text" name="'.e($name).'" id="'.e($name).'" value="'.e(uiDate((string)$value)).'" placeholder="ηη/μμ/εεεε" inputmode="numeric" maxlength="10" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" autocomplete="off" data-european-date data-today="'.e(today()).'"'.($required?' required':'').'></div></div>';
}
