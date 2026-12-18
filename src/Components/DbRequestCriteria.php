<?php
namespace DreamFactory\Core\Components;

use DreamFactory\Core\Contracts\ServiceRequestInterface;
use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Enums\ApiOptions;
use DreamFactory\Core\Enums\DbComparisonOperators;
use DreamFactory\Core\Enums\DbLogicalOperators;
use DreamFactory\Core\Enums\DbSimpleTypes;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Utility\DataFormatter;
use DreamFactory\Core\Utility\Session as SessionUtility;
use Config;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Utility\Session;

/**
 * Class DbRequestCriteria
 *
 * @package DreamFactory\Core\Components
 */
trait DbRequestCriteria
{
    /** @var  ServiceRequestInterface */
//    protected $request; // Not liked by PHP 5.6 - redeclaration warning

    protected function getMaxRecordsReturnedLimit()
    {
        // some classes define their own default
        $default = defined('static::MAX_RECORDS_RETURNED') ? static::MAX_RECORDS_RETURNED : 1000;

        return intval(\Config::get('database.max_records_returned', $default));
    }

    /**
     * Builds the selection criteria from request and returns it.
     *
     * @return array
     */
    protected function getSelectionCriteria()
    {
        $options = $this->request->getParameters();
        $payload = $this->getPayloadData();
        $options = array_merge($options, $payload);
        $this->request->setParameters($options);

        $criteria = [
            'params' => []
        ];

        if (null !== ($value = $this->request->getParameter(ApiOptions::FIELDS))) {
            $criteria['select'] = explode(',', $value);
        } else {
            $criteria['select'] = ['*'];
        }

        if (null !== ($value = $this->request->getParameter(ApiOptions::FILTER))) {
            if (!is_string($value)) {
                // only a filter string can be parsed into a condition
                throw new BadRequestException("The filter must be a string, e.g. name = 'x'.");
            }
            // Named values (":name") from the payload's params are substituted into the
            // filter by the parser, which binds every value as a positional parameter.
            $inParams = $this->request->getPayloadData(ApiOptions::PARAMS);
            $inParams = is_array($inParams) ? $inParams : [];
            //	Add current user ID into parameter array if in condition, but not specified.
            if ((false !== stripos($value, ':user_id')) && !isset($inParams[':user_id'])) {
                $inParams[':user_id'] = SessionUtility::getCurrentUserId();
            }

            /** @type TableSchema $schema */
            /** @noinspection PhpUndefinedMethodInspection */
            $model = $this->getModel();
            $schema = $model->getTableSchema();
            // fields the model hides from its records can not be used in a filter either
            $columns = array_diff_key((array)$schema->getColumns(), array_flip(static::getHiddenFieldNames($model)));
            $native = $this->convertFilterToNative($value, $inParams, [], $columns);
            $criteria['condition'] = $native['where'];
            $criteria['params'] = is_array($native['params']) ? $native['params'] : [];
        }

        $value = intval($this->request->getParameter(ApiOptions::LIMIT));
        $maxAllowed = $this->getMaxRecordsReturnedLimit();
        if (($value < 1) || ($value > $maxAllowed)) {
            // impose a limit to protect server
            $value = $maxAllowed;
        }
        $criteria['limit'] = $value;

        // merge in possible payload options
        $optionNames = [
            ApiOptions::OFFSET,
            ApiOptions::ORDER,
            ApiOptions::GROUP,
        ];

        foreach ($optionNames as $option) {
            if (null !== $value = $this->request->getParameter($option)) {
                $criteria[$option] = $value;
            } elseif (!empty($otherNames = ApiOptions::getAliases($option))) {
                foreach ($otherNames as $other) {
                    if (null !== $value = $this->request->getParameter($other)) {
                        $criteria[$option] = $value;
                    } elseif (null !== $value = $this->request->getPayloadData($other)) {
                        $criteria[$option] = $value;
                    }
                }
            }
            if (!isset($criteria[$option]) && ((null !== $value = $this->request->getPayloadData($option)))) {
                $criteria[$option] = $value;
            }
        }

        foreach ([ApiOptions::ORDER, ApiOptions::GROUP] as $option) {
            if (array_key_exists($option, $criteria)) {
                $terms = static::cleanOrderOrGroup($option, $criteria[$option], $this->getModel());
                if ('' === $terms) {
                    unset($criteria[$option]);
                } else {
                    $criteria[$option] = $terms;
                }
            }
        }

        return $criteria;
    }

    /**
     * Lower case names of the attributes the model hides from its records, other
     * than its primary key. These can not be used to filter, order or group.
     *
     * @param object $model
     *
     * @return array
     */
    protected static function getHiddenFieldNames($model)
    {
        if (!is_object($model) || !method_exists($model, 'getHidden')) {
            return [];
        }

        $key = method_exists($model, 'getKeyName') ? strtolower((string)$model->getKeyName()) : null;
        $names = [];
        foreach ((array)$model->getHidden() as $name) {
            $name = strtolower((string)$name);
            if (('' !== $name) && ($name !== $key)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Returns an order or group list, e.g. "name desc, id", as the column names
     * of the model to sort or group by.
     *
     * Each comma-separated term is a column of the model, optionally qualified
     * with the model's table, e.g. "user.name". An order term may be followed by
     * ASC or DESC (any case). Attributes the model hides from its records, other
     * than its primary key, are not usable. Blank terms are skipped; the result
     * is an empty string when no term is given.
     *
     * @param string $option ApiOptions::ORDER or ApiOptions::GROUP
     * @param mixed  $value
     * @param object $model
     *
     * @return string
     * @throws BadRequestException
     */
    protected static function cleanOrderOrGroup($option, $value, $model)
    {
        if (null === $value) {
            return '';
        }
        if (!is_string($value)) {
            throw new BadRequestException("Invalid $option: the $option must be a comma-separated list of fields.");
        }

        $hidden = static::getHiddenFieldNames($model);
        $columns = null;
        if (is_object($model) && method_exists($model, 'getTableSchema') && ($schema = $model->getTableSchema())) {
            $columns = array_diff_key((array)$schema->getColumns(), array_flip($hidden));
        }
        $table = (is_object($model) && method_exists($model, 'getTable')) ? strtolower((string)$model->getTable()) : '';
        $directions = (ApiOptions::ORDER === $option) ? '(?:\s+(ASC|DESC))?' : '';
        $pattern = '/^(?:([A-Za-z_][A-Za-z0-9_]*)\.)?([A-Za-z_][A-Za-z0-9_]*)' . $directions . '$/i';

        $out = [];
        foreach (explode(',', $value) as $term) {
            if ('' === ($term = trim($term))) {
                continue;
            }
            if (!preg_match($pattern, $term, $matches) ||
                (('' !== $matches[1]) && (strtolower($matches[1]) !== $table))
            ) {
                throw new BadRequestException("Invalid $option: '$term'");
            }
            $name = strtolower($matches[2]);
            if (is_array($columns)) {
                if (!isset($columns[$name])) {
                    throw new BadRequestException("Invalid $option: '$term'");
                }
                $column = $columns[$name];
                $field = (is_object($column) && !empty($column->name)) ? $column->name : $matches[2];
            } elseif (in_array($name, $hidden, true)) {
                throw new BadRequestException("Invalid $option: '$term'");
            } else {
                $field = $matches[2];
            }
            $direction = isset($matches[3]) ? strtoupper($matches[3]) : '';
            $out[] = ('' === $direction) ? $field : "$field $direction";
        }

        return implode(',', $out);
    }

    /**
     * Take in a ANSI SQL filter string (WHERE clause)
     * or our generic NoSQL filter array or partial record
     * and parse it to the service's native filter criteria.
     * The filter string can have substitution parameters such as
     * ':name', in which case an associative array is expected,
     * for value substitution.
     *
     * @param string | array $filter       SQL WHERE clause filter string
     * @param array          $params       Array of substitution values
     * @param array          $ss_filters   Server-side filters to apply
     * @param array          $avail_fields All available fields for the table
     *
     * @return mixed
     */
    protected function convertFilterToNative($filter, $params = [], $ss_filters = [], $avail_fields = [])
    {
        // interpret any parameter values as lookups
        $params = (is_array($params) ? static::interpretRecordValues($params) : []);
        $serverFilter = $this->buildQueryStringFromData($ss_filters);

        $outParams = [];
        if (empty($filter)) {
            $filter = $serverFilter;
        } elseif (is_string($filter)) {
            if (!empty($serverFilter)) {
                $filter = '(' . $filter . ') ' . DbLogicalOperators::AND_STR . ' (' . $serverFilter . ')';
            }
        } elseif (is_array($filter)) {
            // todo parse client filter?
            $filter = '';
            if (!empty($serverFilter)) {
                $filter = '(' . $filter . ') ' . DbLogicalOperators::AND_STR . ' (' . $serverFilter . ')';
            }
        }

        SessionUtility::replaceLookups($filter);
        $filterString = $this->parseFilterString($filter, $outParams, $avail_fields, $params);
        // The condition is combined with other conditions, e.g. "(<condition>) AND ...",
        // so it must be a complete group on its own.
        if (!empty($filterString) && !static::parenthesesAreBalanced($filterString)) {
            throw new BadRequestException('Unbalanced parentheses in filter request.');
        }

        return ['where' => $filterString, 'params' => $outParams];
    }

    /**
     * True when every parenthesis in an emitted SQL fragment is matched and no
     * prefix closes a group it never opened. Values are bound as parameters, so
     * the fragment carries no string literals whose parentheses would count.
     *
     * @param string $sql
     *
     * @return bool
     */
    protected static function parenthesesAreBalanced($sql)
    {
        $depth = 0;
        $len = strlen((string)$sql);
        for ($i = 0; $i < $len; $i++) {
            if ($sql[$i] === '(') {
                $depth++;
            } elseif ($sql[$i] === ')' && --$depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    /**
     * @param       $filter_info
     *
     * @return null|string
     * @throws \DreamFactory\Core\Exceptions\InternalServerErrorException
     */
    protected function buildQueryStringFromData($filter_info)
    {
        $filters = array_get($filter_info, 'filters');
        if (empty($filters)) {
            return null;
        }

        $sql = '';
        $combiner = array_get($filter_info, 'filter_op', DbLogicalOperators::AND_STR);
        foreach ($filters as $key => $filter) {
            if (!empty($sql)) {
                $sql .= " $combiner ";
            }

            $name = array_get($filter, 'name');
            $op = strtoupper(array_get($filter, 'operator'));
            if (empty($name) || empty($op)) {
                // log and bail
                throw new InternalServerErrorException('Invalid server-side filter configuration detected.');
            }

            if (DbComparisonOperators::requiresNoValue($op)) {
                $sql .= "($name $op)";
            } else {
                $value = array_get($filter, 'value');
                $sql .= "($name $op $value)";
            }
        }

        return $sql;
    }

    /**
     * @param string         $filter
     * @param array          $out_params
     * @param ColumnSchema[] $fields_info
     * @param array          $in_params
     *
     * @return string
     * @throws \DreamFactory\Core\Exceptions\BadRequestException
     * @throws \Exception
     */
    protected function parseFilterString($filter, array &$out_params, $fields_info, array $in_params = [])
    {
        if (empty($filter)) {
            return null;
        }

        $filter = DbLogicalOperators::wrapBareConditions(trim($filter));
        // todo use smarter regex
        // handle logical operators first
        $logicalOperators = DbLogicalOperators::getDefinedConstants();
        foreach ($logicalOperators as $logicalOp) {
            if (DbLogicalOperators::NOT_STR === $logicalOp) {
                // NOT(a = 1)  or NOT (a = 1)format
                if ((0 === stripos($filter, $logicalOp . ' (')) || (0 === stripos($filter, $logicalOp . '('))) {
                    $parts = trim(substr($filter, 3));
                    $parts = $this->parseFilterString($parts, $out_params, $fields_info, $in_params);

                    return static::localizeOperator($logicalOp) . $parts;
                }
            } else {
                // (a = 1) AND (b = 2) format or (a = 1)AND(b = 2) format
                $filter = str_ireplace(')' . $logicalOp . '(', ') ' . $logicalOp . ' (', $filter);
                $paddedOp = ') ' . $logicalOp . ' (';
                if (false !== $pos = stripos($filter, $paddedOp)) {
                    if (DbLogicalOperators::NOR_STR === $logicalOp) {
                        throw new BadRequestException("Logical operator 'NOR' is not supported in this filter.");
                    }
                    $left = trim(substr($filter, 0, $pos)) . ')'; // add back right )
                    $right = '(' . trim(substr($filter, $pos + strlen($paddedOp))); // adding back left (
                    $left = $this->parseFilterString($left, $out_params, $fields_info, $in_params);
                    $right = $this->parseFilterString($right, $out_params, $fields_info, $in_params);

                    return $left . ' ' . static::localizeOperator($logicalOp) . ' ' . $right;
                }
            }
        }

        $wrap = false;
        if ((0 === strpos($filter, '(')) && ((strlen($filter) - 1) === strrpos($filter, ')'))) {
            // remove unnecessary wrapping ()
            $filter = substr($filter, 1, -1);
            $wrap = true;
            // (a=1 AND b=2): the wrapper hid a bare logical operator from
            // wrapBareConditions() above (it only splits at depth 0). Re-run on the inner.
            $inner = DbLogicalOperators::wrapBareConditions($filter);
            if ($inner !== $filter) {
                return '(' . $this->parseFilterString($inner, $out_params, $fields_info, $in_params) . ')';
            }
        }

        // Splitting on logical operators can leave grouping parentheses at either
        // end of a condition. Set aside only the leading run of "(" and the
        // trailing run of ")". A function call in the value, such as NOW() in
        // "created_date < NOW()", keeps its own "(" here; its ")" is handed back
        // to the value below.
        [$leftParen, $filter, $rightParen] = static::splitOuterParentheses($filter);

        // the rest should be comparison operators
        // Note: order matters here!
        $sqlOperators = DbComparisonOperators::getParsingOrder();
        foreach ($sqlOperators as $sqlOp) {
            $paddedOp = static::padOperator($sqlOp);
            if (false !== $pos = stripos($filter, $paddedOp)) {
                $field = trim(substr($filter, 0, $pos));
                $negate = false;
                if (false !== strpos($field, ' ')) {
                    $parts = explode(' ', $field);
                    $partsCount = count($parts);
                    if (($partsCount > 1) &&
                        (0 === strcasecmp($parts[$partsCount - 1], trim(DbLogicalOperators::NOT_STR)))
                    ) {
                        // negation on left side of operator
                        array_pop($parts);
                        $field = implode(' ', $parts);
                        $negate = true;
                    }
                }
                /** @type ColumnSchema $info */
                if (null === $info = array_get($fields_info, strtolower($field))) {
                    // This could be SQL injection attempt or bad field
                    throw new BadRequestException("Invalid or unparsable field in filter request: '$field'");
                }

                // make sure we haven't chopped off right side too much
                $value = trim(substr($filter, $pos + strlen($paddedOp)));
                if ((0 !== strpos($value, "'")) && (0 !== strpos($value, '"')) &&
                    (0 !== $lpc = substr_count($value, '(')) &&
                    ($lpc > $rpc = substr_count($value, ')'))
                ) {
                    // add back to value from right
                    $need = $lpc - $rpc;
                    if (('(' === substr($value, -1)) && (strlen((string)$rightParen) < $need)) {
                        // The value ends with a "(" that nothing in the condition closes,
                        // e.g. "created_date < NOW(" or "name = abc(".
                        throw new BadRequestException('Unbalanced parentheses in filter request.');
                    }
                    $value .= str_repeat(')', $need);
                    $rightParen = substr((string)$rightParen, $need);
                }
                if (DbComparisonOperators::requiresValueList($sqlOp)) {
                    if ((0 === strpos($value, '(')) && ((strlen($value) - 1) === strrpos($value, ')'))) {
                        // remove wrapping ()
                        $value = substr($value, 1, -1);
                        $parsed = [];
                        foreach (explode(',', $value) as $each) {
                            $parsed[] = $this->parseFilterValue(trim($each), $info, $out_params, $in_params);
                        }
                        $value = '(' . implode(',', $parsed) . ')';
                    } else {
                        throw new BadRequestException('Filter value lists must be wrapped in parentheses.');
                    }
                } elseif (DbComparisonOperators::requiresNoValue($sqlOp)) {
                    $value = null;
                } else {
                    static::modifyValueByOperator($sqlOp, $value);
                    $value = $this->parseFilterValue($value, $info, $out_params, $in_params);
                }

                $sqlOp = static::localizeOperator($sqlOp);
                if ($negate) {
                    $sqlOp = DbLogicalOperators::NOT_STR . ' ' . $sqlOp;
                }

                $out = $info->quotedName . " $sqlOp";
                $out .= (isset($value) ? " $value" : null);
                if ($leftParen) {
                    $out = $leftParen . $out;
                }
                if ($rightParen) {
                    $out .= $rightParen;
                }

                return ($wrap ? '(' . $out . ')' : $out);
            }
        }

        // This could be SQL injection attempt or unsupported filter arrangement
        throw new BadRequestException('Invalid or unparsable filter request.');
    }

    /**
     * @param mixed        $value
     * @param ColumnSchema $info
     * @param array        $out_params
     * @param array        $in_params
     *
     * @return int|null|string
     * @throws BadRequestException
     */
    protected function parseFilterValue($value, ColumnSchema $info, array &$out_params, array $in_params = [])
    {
        // if a named replacement parameter, un-name it because Laravel can't handle named parameters
        $fromParams = false;
        if (is_array($in_params) && is_string($value) && (0 === strpos($value, ':'))) {
            if (array_key_exists($name = $value, $in_params)) {
                $value = $in_params[$name];
                $fromParams = true;
                if (!is_null($value) && !is_scalar($value)) {
                    throw new BadRequestException("Filter parameter '$name' must be a single value.");
                }
            }
        }

        if (is_string($value)) {
            if (static::isFilterFunction($value, !$fromParams)) {
                // One of the recognized no-argument SQL functions, written as NOW() or
                // (NOW()) in the filter, is used as is. A value supplied through params
                // is used as is only in the (NOW()) form. Any other value, including
                // other parenthesized text, is bound as a parameter below.
                return $value;
            }
            if (!$fromParams) {
                // a literal in redundant parentheses, e.g. (2) or ('abc'), is the literal
                $value = static::unwrapFilterLiteral($value);
            }
            // remove quoting on strings if used, i.e. 1.x required them
            if (static::isQuotedFilterValue($value)) {
                $value = substr($value, 1, -1);
            }
        }
        // if not already a replacement parameter, evaluate it
//            $value = $this->dbConn->getSchema()->parseValueForSet($value, $info);

        switch ($info->type) {
            case DbSimpleTypes::TYPE_BOOLEAN:
                // true/false (also 1/0) compare as booleans on every database
                if (is_string($value) || is_int($value)) {
                    $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if (null !== $bool) {
                        $value = $bool;
                    }
                }
                break;

            case DbSimpleTypes::TYPE_INTEGER:
            case DbSimpleTypes::TYPE_ID:
            case DbSimpleTypes::TYPE_REF:
            case DbSimpleTypes::TYPE_USER_ID:
            case DbSimpleTypes::TYPE_USER_ID_ON_CREATE:
            case DbSimpleTypes::TYPE_USER_ID_ON_UPDATE:
                if (!is_int($value)) {
                    if (!(ctype_digit($value))) {
                        throw new BadRequestException("Field '{$info->getName(true)}' must be a valid integer.");
                    } else {
                        $value = intval($value);
                    }
                }
                break;

            case DbSimpleTypes::TYPE_DECIMAL:
            case DbSimpleTypes::TYPE_DOUBLE:
            case DbSimpleTypes::TYPE_FLOAT:
                break;

            case DbSimpleTypes::TYPE_STRING:
            case DbSimpleTypes::TYPE_TEXT:
                break;

            // special checks
            case DbSimpleTypes::TYPE_DATE:
                $cfgFormat = Config::get('df.db.date_format');
                $outFormat = 'Y-m-d';
                $value = static::formatFilterDateTime($outFormat, $value, $cfgFormat, $info);
                break;

            case DbSimpleTypes::TYPE_TIME:
                $cfgFormat = Config::get('df.db.time_format');
                $outFormat = 'H:i:s.u';
                $value = static::formatFilterDateTime($outFormat, $value, $cfgFormat, $info);
                break;

            case DbSimpleTypes::TYPE_DATETIME:
                $cfgFormat = Config::get('df.db.datetime_format');
                $outFormat = 'Y-m-d H:i:s';
                $value = static::formatFilterDateTime($outFormat, $value, $cfgFormat, $info);
                break;

            case DbSimpleTypes::TYPE_TIMESTAMP:
            case DbSimpleTypes::TYPE_TIMESTAMP_ON_CREATE:
            case DbSimpleTypes::TYPE_TIMESTAMP_ON_UPDATE:
                $cfgFormat = Config::get('df.db.timestamp_format');
                $outFormat = 'Y-m-d H:i:s';
                $value = static::formatFilterDateTime($outFormat, $value, $cfgFormat, $info);
                break;

            default:
                break;
        }

        $out_params[] = $value;
        $value = '?';

        return $value;
    }

    /**
     * @param string       $out_format
     * @param mixed        $value
     * @param string|null  $in_format
     * @param ColumnSchema $info
     *
     * @return string
     * @throws BadRequestException
     */
    protected static function formatFilterDateTime($out_format, $value, $in_format, ColumnSchema $info)
    {
        try {
            return DataFormatter::formatDateTime($out_format, $value, $in_format);
        } catch (\Exception $ex) {
            throw new BadRequestException("Field '{$info->getName(true)}' must be a valid date or time.");
        }
    }

    /**
     * True when a filter value is one of the recognized no-argument SQL functions
     * that can be used directly, in one pair of parentheses ((NOW())) or, when
     * $allowBare is true, also bare (NOW()). Everything else is bound as a
     * parameter.
     *
     * @param string $value
     * @param bool   $allowBare
     *
     * @return bool
     */
    protected static function isFilterFunction($value, $allowBare = true)
    {
        $function = '(?:NOW|CURDATE|CURTIME|UUID|CURRENT_TIMESTAMP|CURRENT_DATE|CURRENT_TIME|GETDATE|GETUTCDATE|NEWID|SYSDATE|SYSDATETIME)\(\)';
        $forms = '\(' . $function . '\)' . ($allowBare ? '|' . $function : '');

        return (bool)preg_match('/^(?:' . $forms . ')$/i', trim((string)$value));
    }

    /**
     * A number or quoted string in redundant parentheses, such as (2) or ('abc'),
     * without the parentheses. Any other value is returned unchanged.
     *
     * @param string $value
     *
     * @return string
     */
    protected static function unwrapFilterLiteral($value)
    {
        $inner = $value;
        while ((strlen($inner) > 1) && ('(' === $inner[0]) && (')' === substr($inner, -1))) {
            $inner = trim(substr($inner, 1, -1));
        }

        if (($inner !== $value) && (is_numeric($inner) || static::isQuotedFilterValue($inner))) {
            return $inner;
        }

        return $value;
    }

    /**
     * Whether a filter value is wrapped in matching single or double quotes.
     *
     * @param string $value
     *
     * @return bool
     */
    protected static function isQuotedFilterValue($value)
    {
        return (0 === strcmp("'" . trim($value, "'") . "'", $value)) ||
            (0 === strcmp('"' . trim($value, '"') . '"', $value));
    }

    /**
     * Split a single condition into the grouping parentheses around it and the
     * condition itself: [leading "(" run or null, condition, trailing ")" run or
     * null]. Only "(" are taken from the start and only ")" from the end, so
     * "created_date < NOW())" gives [null, "created_date < NOW(", "))"];
     * parseFilterString() then returns the ")" the value needs.
     *
     * @param string $condition
     *
     * @return array
     */
    protected static function splitOuterParentheses($condition)
    {
        $condition = (string)$condition;
        $leading = strspn($condition, '(');
        $body = substr($condition, $leading);
        $inner = rtrim($body, ')');
        $trailing = strlen($body) - strlen($inner);

        return [
            $leading ? substr($condition, 0, $leading) : null,
            $inner,
            $trailing ? substr($body, -$trailing) : null,
        ];
    }

    public static function padOperator($operator)
    {
        if (ctype_alpha($operator)) {
            if (DbComparisonOperators::requiresNoValue($operator)) {
                return ' ' . $operator;
            }

            return ' ' . $operator . ' ';
        }

        return $operator;
    }

    public static function localizeOperator($operator)
    {
        switch ($operator) {
            // Logical
            case DbLogicalOperators::AND_SYM:
                return DbLogicalOperators::AND_STR;
            case DbLogicalOperators::OR_SYM:
                return DbLogicalOperators::OR_STR;
            // Comparison
            case DbComparisonOperators::EQ_STR:
                return DbComparisonOperators::EQ;
            case DbComparisonOperators::NE_STR:
                return DbComparisonOperators::NE;
            case DbComparisonOperators::NE_2:
                return DbComparisonOperators::NE;
            case DbComparisonOperators::GT_STR:
                return DbComparisonOperators::GT;
            case DbComparisonOperators::GTE_STR:
                return DbComparisonOperators::GTE;
            case DbComparisonOperators::LT_STR:
                return DbComparisonOperators::LT;
            case DbComparisonOperators::LTE_STR:
                return DbComparisonOperators::LTE;
            // Value-Modifying Operators
            case DbComparisonOperators::CONTAINS:
            case DbComparisonOperators::STARTS_WITH:
            case DbComparisonOperators::ENDS_WITH:
                return DbComparisonOperators::LIKE;
            default:
                return $operator;
        }
    }

    public static function modifyValueByOperator($operator, &$value)
    {
        switch ($operator) {
            // Value-Modifying Operators
            case DbComparisonOperators::CONTAINS:
                $value = '%' . $value . '%';
                break;
            case DbComparisonOperators::STARTS_WITH:
                $value = $value . '%';
                break;
            case DbComparisonOperators::ENDS_WITH:
                $value = '%' . $value;
                break;
        }
    }

    /**
     * @param $value
     *
     * @return bool|int|null|string
     */
    public static function interpretFilterValue($value)
    {
        // all other data types besides strings, just return
        if (!is_string($value) || empty($value)) {
            return $value;
        }

        $end = strlen($value) - 1;
        // filter string values should be wrapped in matching quotes
        if (((0 === strpos($value, '"')) && ($end === strrpos($value, '"'))) ||
            ((0 === strpos($value, "'")) && ($end === strrpos($value, "'")))
        ) {
            return substr($value, 1, $end - 1);
        }

        // check for boolean or null values
        switch (strtolower($value)) {
            case 'true':
                return true;
            case 'false':
                return false;
            case 'null':
                return null;
        }

        if (is_numeric($value)) {
            return $value + 0; // trick to get int or float
        }

        // the rest should be lookup keys, or plain strings
        SessionUtility::replaceLookups($value);

        return $value;
    }

    /**
     * @param array $record
     *
     * @return array
     */
    public static function interpretRecordValues($record)
    {
        if (!is_array($record) || empty($record)) {
            return $record;
        }

        foreach ($record as $field => $value) {
            SessionUtility::replaceLookups($value);
            $record[$field] = $value;
        }

        return $record;
    }
}