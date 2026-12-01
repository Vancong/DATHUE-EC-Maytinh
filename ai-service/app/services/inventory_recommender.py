from __future__ import annotations

import math
from typing import Any


def compute_product_recommendation(
    product_id: int,
    sku: str,
    product_name: str,
    current_stock: int,
    min_stock: int,
    horizon_days: int,
    forecast_demand: float,
    demand_std_daily: float = 0.5,
    incoming_stock: int = 0,
    lead_time_days: int = 5,
    safety_stock_days: int = 2,
    service_level_z: float = 1.65,
    overstock_days_threshold: int = 75,
) -> dict[str, Any]:
    """
    Compute Reorder Point, Safety Stock, Target Stock, Recommended Import Quantity,
    and Risk Alert classification without double-counting Safety Stock.

    Formulas:
    - Average Daily Demand (d_bar) = Forecast Demand / Horizon Days
    - Safety Stock (SS) = ceil(max(Z * sigma_d * sqrt(Lead Time), d_bar * Safety Stock Days))
      (0 when Forecast Demand <= 0)
    - Reorder Point (ROP) = ceil(d_bar * Lead Time + SS)
    - Effective Coverage Demand = max(Forecast Demand, d_bar * Lead Time)
    - Target Stock = ceil(Effective Coverage Demand + SS)
    - Recommended Quantity = max(0, Target Stock - Available Stock - Incoming Stock)
    """
    available = max(0, int(current_stock))
    incoming = max(0, int(incoming_stock))
    min_stk = max(0, int(min_stock))
    h_days = max(1, int(horizon_days))
    lt_days = max(1, int(lead_time_days))
    ss_days = max(0, int(safety_stock_days))

    f_demand = max(0.0, float(forecast_demand))
    avg_daily = f_demand / float(h_days)

    if f_demand <= 0.01:
        safety_stock = 0
    else:
        stat_ss = float(service_level_z) * max(0.1, float(demand_std_daily)) * math.sqrt(float(lt_days))
        day_ss = avg_daily * float(ss_days)
        safety_stock = int(math.ceil(max(stat_ss, day_ss)))

    lead_time_demand = avg_daily * float(lt_days)
    reorder_point = int(math.ceil(lead_time_demand + float(safety_stock)))

    # Coverage period covers at least the supplier lead time; safety stock is added ONCE
    effective_coverage_demand = max(f_demand, lead_time_demand)
    target_stock = int(math.ceil(effective_coverage_demand + float(safety_stock)))

    recommended_qty = max(0, target_stock - available - incoming)

    days_of_supply = round(available / avg_daily, 1) if avg_daily >= 0.02 else None

    # Risk & Alert classification
    if available <= 0 or (avg_daily >= 0.05 and available < lead_time_demand):
        alert_level = "CRITICAL"
        if available <= 0:
            explanation = (
                f"Nguy cơ đứt gãy nguồn cung (CRITICAL): Tồn kho hiện tại đã hết ({available} chiếc). "
                f"Dự báo nhu cầu {h_days} ngày tới là {f_demand:.1f} chiếc (~{avg_daily:.2f}/ngày). "
                f"Khuyến nghị nhập gấp {recommended_qty} chiếc (bao gồm {safety_stock} chiếc tồn an toàn)."
            )
        else:
            explanation = (
                f"Nguy cơ thiếu hàng trước khi hàng về (CRITICAL): Tồn hiện tại ({available} chiếc) chỉ đủ bán khoảng "
                f"{days_of_supply} ngày, thấp hơn nhu cầu trong thời gian chờ cung ứng {lt_days} ngày "
                f"({lead_time_demand:.1f} chiếc). Khuyến nghị nhập thêm {recommended_qty} chiếc."
            )
    elif available <= reorder_point or available <= min_stk or recommended_qty > 0:
        alert_level = "WARNING"
        explanation = (
            f"Cảnh báo tồn kho thấp (WARNING): Tồn kho hiện tại ({available} chiếc) đang thấp hơn mức mục tiêu "
            f"{h_days} ngày ({target_stock} chiếc, điểm đặt hàng lại ROP = {reorder_point}, ngưỡng báo min_stock = {min_stk}). "
            f"Dự báo bán {f_demand:.1f} chiếc trong {h_days} ngày tới. Đề xuất nhập bổ sung {recommended_qty} chiếc."
        )
    elif available > max(min_stk * 3, 15) and (
        days_of_supply is None or days_of_supply > float(overstock_days_threshold)
    ):
        alert_level = "OVERSTOCK"
        dos_text = f"~{days_of_supply} ngày" if days_of_supply is not None else "> 180 ngày (nhu cầu rất thấp)"
        explanation = (
            f"Tồn kho dư thừa (OVERSTOCK): Hiện tồn {available} chiếc ({dos_text} tiêu thụ, vượt ngưỡng {overstock_days_threshold} ngày) "
            f"trong khi nhu cầu dự báo {h_days} ngày chỉ khoảng {f_demand:.1f} chiếc. "
            f"Không cần nhập thêm (0 chiếc); nên cân nhắc chạy khuyến mãi đẩy hàng tồn."
        )
    else:
        alert_level = "NORMAL"
        dos_text = f"~{days_of_supply} ngày" if days_of_supply is not None else "dồi dào"
        explanation = (
            f"Tồn kho cân đối (NORMAL): Tồn hiện tại ({available} chiếc, đủ dùng {dos_text}) đáp ứng đủ "
            f"nhu cầu dự báo {h_days} ngày ({f_demand:.1f} chiếc) cộng mức dự phòng an toàn ({safety_stock} chiếc). "
            f"Chưa cần nhập thêm hàng."
        )

    return {
        "product_id": int(product_id),
        "sku": sku,
        "product_name": product_name,
        "current_stock": available,
        "min_stock": min_stk,
        "incoming_stock": incoming,
        "horizon_days": h_days,
        "forecast_demand": round(f_demand, 2),
        "avg_daily_demand": round(avg_daily, 2),
        "lead_time_days": lt_days,
        "safety_stock": safety_stock,
        "reorder_point": reorder_point,
        "target_stock": target_stock,
        "recommended_import_quantity": recommended_qty,
        "days_of_supply": days_of_supply,
        "alert_level": alert_level,
        "explanation": explanation,
    }
