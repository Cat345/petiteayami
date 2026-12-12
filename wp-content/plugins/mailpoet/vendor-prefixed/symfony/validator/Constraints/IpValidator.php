<?php
namespace MailPoetVendor\Symfony\Component\Validator\Constraints;
if (!defined('ABSPATH')) exit;
use MailPoetVendor\Symfony\Component\Validator\Constraint;
use MailPoetVendor\Symfony\Component\Validator\ConstraintValidator;
use MailPoetVendor\Symfony\Component\Validator\Exception\UnexpectedTypeException;
use MailPoetVendor\Symfony\Component\Validator\Exception\UnexpectedValueException;
class IpValidator extends ConstraintValidator
{
private const NON_PUBLIC_V4_SUBNETS = [
'0.0.0.0/8',
'10.0.0.0/8',
'100.64.0.0/10',
'127.0.0.0/8',
'169.254.0.0/16',
'172.16.0.0/12',
'192.0.2.0/24',
'192.168.0.0/16',
'198.18.0.0/15',
'198.51.100.0/24',
'203.0.113.0/24',
'240.0.0.0/4',
];
private const NON_PUBLIC_V6_SUBNETS = [
'::1/128',
'fc00::/7',
'fe80::/10',
'::ffff:0:0/96',
'::/96',
'2002::/16',
'2001::/32',
'2001:db8::/32',
'2001:0002::/48',
'64:ff9b::/96',
'64:ff9b:1::/48',
];
public function validate($value, Constraint $constraint)
{
if (!$constraint instanceof Ip) {
throw new UnexpectedTypeException($constraint, Ip::class);
}
if (null === $value || '' === $value) {
return;
}
if (!\is_scalar($value) && !(\is_object($value) && method_exists($value, '__toString'))) {
throw new UnexpectedValueException($value, 'string');
}
$value = (string) $value;
if (null !== $constraint->normalizer) {
$value = ($constraint->normalizer)($value);
}
switch ($constraint->version) {
case Ip::V4:
$flag = \FILTER_FLAG_IPV4;
break;
case Ip::V6:
$flag = \FILTER_FLAG_IPV6;
break;
case Ip::V4_NO_PRIV:
$flag = \FILTER_FLAG_IPV4 | \FILTER_FLAG_NO_PRIV_RANGE;
break;
case Ip::V6_NO_PRIV:
$flag = \FILTER_FLAG_IPV6 | \FILTER_FLAG_NO_PRIV_RANGE;
break;
case Ip::ALL_NO_PRIV:
$flag = \FILTER_FLAG_NO_PRIV_RANGE;
break;
case Ip::V4_NO_RES:
$flag = \FILTER_FLAG_IPV4 | \FILTER_FLAG_NO_RES_RANGE;
break;
case Ip::V6_NO_RES:
$flag = \FILTER_FLAG_IPV6 | \FILTER_FLAG_NO_RES_RANGE;
break;
case Ip::ALL_NO_RES:
$flag = \FILTER_FLAG_NO_RES_RANGE;
break;
case Ip::V4_ONLY_PUBLIC:
$flag = \FILTER_FLAG_IPV4 | \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE;
break;
case Ip::V6_ONLY_PUBLIC:
$flag = \FILTER_FLAG_IPV6 | \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE;
break;
case Ip::ALL_ONLY_PUBLIC:
$flag = \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE;
break;
default:
$flag = 0;
break;
}
$isValid = (bool) filter_var($value, \FILTER_VALIDATE_IP, $flag);
if ($isValid && $flag & (\FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE)) {
$isValid = !self::isNonPublicIp($value);
}
if (!$isValid) {
$this->context->buildViolation($constraint->message)->setParameter('{{ value }}', $this->formatValue($value))->setCode(Ip::INVALID_IP_ERROR)->addViolation();
}
}
private static function isNonPublicIp(string $ip): bool
{
if (\false === $packed = @inet_pton($ip)) {
return \true;
}
$subnets = 4 === \strlen($packed) ? self::NON_PUBLIC_V4_SUBNETS : self::NON_PUBLIC_V6_SUBNETS;
foreach ($subnets as $subnet) {
[$address, $bits] = explode('/', $subnet);
$bytes = (int) $bits >> 3;
$extraBits = (int) $bits & 7;
if (\false === $prefix = inet_pton($address)) {
return \true;
}
if (substr($packed, 0, $bytes) !== substr($prefix, 0, $bytes)) {
continue;
}
if (!$extraBits) {
return \true;
}
$mask = 0xff << 8 - $extraBits & 0xff;
if ((\ord($packed[$bytes]) & $mask) === (\ord($prefix[$bytes]) & $mask)) {
return \true;
}
}
return \false;
}
}
