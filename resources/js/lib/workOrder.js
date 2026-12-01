/**
 * Units of a component that producing `produced` of `planned` takes, as
 * WorkOrderService::complete() counts them: in whole hundredths, so that
 * 100 * 55 / 100 does not land just above 55 and round up to 56.
 */
export function componentUnits(required, produced, planned) {
    if (!(planned > 0)) return 0;

    return Math.ceil(Math.round(Number(required) * 100) * produced / (100 * planned));
}
