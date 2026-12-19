"""Verify two independent seller closes across an installed candidate and its restored backup."""

import json

from run import mysql


OPEN = 1776000000
CUT = OPEN + 3600
END = CUT + 3600


def pin_fixture_dates(database):
    # Keep the timestamps of the preflight's synthetic receipts independent of the test clock.
    mysql(f"""USE {database};
        UPDATE checkout_draft SET created_at={OPEN + 1}, expires_at={OPEN + 1800}
            WHERE request_reference IN ('fixture-delivered', 'fixture-delivered-beta') AND tenant_id IN (921, 922);
        UPDATE checkout_seller_invoice AS i JOIN checkout_draft AS d ON i.draft_id=d.id
            SET i.issued_at={OPEN + 2}
            WHERE d.request_reference IN ('fixture-delivered', 'fixture-delivered-beta') AND d.tenant_id IN (921, 922);
        UPDATE checkout_seller_payment SET received_at={OPEN + 10}
            WHERE payment_id IN ('fixture-paid-delivery', 'fixture-paid-beta') AND tenant_id IN (921, 922);
        UPDATE checkout_seller_credit_hold SET updated_at={OPEN + 11} WHERE tenant_id IN (921, 922);
        UPDATE checkout_seller_credit_settlement SET recorded_at={CUT} WHERE tenant_id=921
            AND receipt_reference='fixture-seller-settlement';
        UPDATE checkout_seller_refund SET recorded_at={CUT + 1} WHERE tenant_id IN (921, 922)
            AND receipt_reference='fixture-refund';
    """)


def movement(kind, reference, amount):
    return {"kind": kind, "referenceHex": reference.encode().hex(), "amountToman": amount}


def controls():
    # Independent expectations for the two retail receipts, the settlement and the two refunds.
    cases = (
        ("alpha", 921, "fixture-paid-delivery", "10000", "12500", "11250", "1600", "-800", "1250"),
        ("beta", 922, "fixture-paid-beta", "20000", "22500", "20000", "1100", "0", "2500"),
    )
    for name, seller, reference, opening, carry, closing, debt, ending_debt, refund in cases:
        common = {"sellerId": seller, "unit": "whole_toman"}
        yield name, {**common, "from": OPEN, "until": CUT, "openingRetailFundsToman": opening,
                     "closingRetailFundsToman": carry, "openingWholesaleToman": "0", "closingWholesaleToman": debt,
                     "movements": [movement("retail_receipt", reference, "2500")]}

        movements = [movement("retail_refund", "fixture-refund", refund)]
        if name == "alpha":
            movements.append(movement("settlement", "fixture-seller-settlement", "1600"))
        yield name, {**common, "from": CUT, "until": END, "openingRetailFundsToman": carry,
                     "closingRetailFundsToman": closing, "openingWholesaleToman": debt, "closingWholesaleToman": ending_debt,
                     "movements": movements}


def close_seller_periods(work, credit, replay=False):
    snapshots = {"alpha": [], "beta": []}
    for name, statement in controls():
        period = work / "seller-period-statement.json"
        period.write_text(json.dumps(statement))
        result = credit("close-period", name, str(period))
        saved = credit("closed-period", name, str(statement["until"]))
        report = saved["report"]
        if (result != {**saved, "status": "replayed" if replay else "closed"} or saved["status"] != "closed"
                or not report["reconciled"] or report["movementDifferences"] or any(
                    value != "0" for value in report["balanceDifferencesToman"].values()) or any(
                    report[key] != value for key, value in statement.items() if key != "movements")):
            raise RuntimeError(f"Period close or its balances changed for {name} at {statement['until']}")
        snapshots[name].append(saved)
    return snapshots


def summarize_seller_periods(snapshots):
    return {name: [{key: result["report"][key] for key in (
        "from", "until", "openingRetailFundsToman", "closingRetailFundsToman", "openingWholesaleToman",
        "closingWholesaleToman", "balanceDifferencesToman", "movementDifferences", "reconciled",
    )} for result in periods] for name, periods in snapshots.items()}


def verify_seller_periods(work, credit, expected):
    actual = close_seller_periods(work, credit, replay=True)
    if actual != expected:
        raise RuntimeError("Stored seller reports, documents or close timestamps changed after recovery")
    return summarize_seller_periods(actual)
