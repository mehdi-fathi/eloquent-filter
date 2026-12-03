<?php

namespace eloquentFilter\QueryFilter\Detection\Detector;

use eloquentFilter\QueryFilter\Detection\ConditionsDetect\TypeQueryConditions\WhereDoesntHaveCondition;
use eloquentFilter\QueryFilter\Detection\Contract\DefaultConditionsContract;
use eloquentFilter\QueryFilter\Detection\Contract\DetectorConditionContract;

/**
 * Class DetectorDbCondition.
 */
class DetectorConditionDbCondition implements DetectorConditionContract
{

    /**
     * @var \Illuminate\Support\Collection
     */
    private \Illuminate\Support\Collection $detector;

    /**
     * @param array $detector
     * @see DetectorConditionCondition constructor.
     *
     */
    public function __construct(array $detector)
    {
        $detector_collect = collect($detector);

        $detector_collect->map(function ($detector_obj) {
            if (!empty($detector_obj)) {
                $reflect = new \ReflectionClass($detector_obj);
                if ($reflect->implementsInterface(DefaultConditionsContract::class)) {
                    return $detector_obj;
                }
            }
        })->toArray();

        $this->setDetector($detector_collect);
    }

    /**
     * @param \Illuminate\Support\Collection $detector
     */
    public function setDetector(\Illuminate\Support\Collection $detector): void
    {
        $this->detector = $detector;
    }

    /**
     * @return \Illuminate\Support\Collection
     */
    public function getDetector(): \Illuminate\Support\Collection
    {
        return $this->detector;
    }

    /**
     * @param string $field
     * @param $params
     * @param null $getWhiteListFilter
     * @param bool $hasOverrideMethod
     * @param $className
     * @return string|null
     */
    public function detect(string $field, $params, $getWhiteListFilter = null, bool $hasOverrideMethod = false, $className = null): ?string
    {
        if ($field === WhereDoesntHaveCondition::PARAM_NAME) {
            return WhereDoesntHaveCondition::detect($field, $params);
        }

        $out = $this->getDetector()->map(function ($item) use ($field, $params) {
            /** @see DefaultConditionsContract::detect() */
            $query = $item::detect($field, $params);

            if (!empty($query)) {
                return $query;
            }
        })->filter();

        return $out->first();
    }
}
