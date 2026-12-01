# 13. ĐẶC TẢ API NỘI BỘ PYTHON AI SERVICE (AI API REFERENCE)

Tài liệu đặc tả chi tiết toàn bộ RESTful API của dịch vụ **TechStore AI Forecasting Service** (FastAPI, mặc định chạy tại `http://127.0.0.1:8001`).

---

## 1. Cơ Chế Bảo Mật & Quy Ước Chung

- **Xác thực nội bộ (Internal Service Authentication):**
  - Mọi endpoint dưới tiền tố `/api/v1/*` bắt buộc truyền HTTP Header:
    ```http
    X-AI-Service-Token: <AI_SERVICE_TOKEN>
    ```
  - Token được kiểm tra bằng thuật toán so sánh hằng thời gian `hmac.compare_digest` để chống tấn công định thời (Timing Attack).
  - Thiếu header trả về `401 Unauthorized`; sai token trả về `403 Forbidden`.
- **Kiến trúc gọi API:** Trình duyệt của người dùng **không bao giờ** gọi trực tiếp vào cổng `8001`. Chỉ Backend Laravel (`AIServiceClient.php`) giao tiếp nội bộ server-to-server với FastAPI.
- **CORS:** Giới hạn danh sách nguồn hợp lệ qua biến `AI_ALLOWED_ORIGINS`.

---

## 2. Danh Mục Endpoints

### 2.1. `GET /health`
Kiểm tra tình trạng sống của AI Service, kết nối cơ sở dữ liệu và trạng thái mô hình hiện hành (không yêu cầu token).

**Response `200 OK`:**
```json
{
  "status": "ok",
  "service": "TechStore AI Forecasting Service",
  "database_connected": true,
  "model_ready": true,
  "model_version": "xgb-v20261201-110503",
  "trained_at": "2026-12-01T11:05:03.678716+00:00"
}
```

---

### 2.2. `POST /api/v1/training/train`
Kích hoạt quy trình trích xuất dữ liệu lịch sử, tạo 22 đặc trưng chuỗi thời gian, chia Chronological Train/Val/Test, huấn luyện mô hình `XGBRegressor`, đánh giá đối chiếu Baseline và lưu trữ model ra đĩa.

**Request Body:**
```json
{
  "data_source": "auto",
  "lookback_days": 180
}
```
- `data_source`: `"auto"` | `"demo_dataset"` | `"real_orders"`.
- `lookback_days`: số nguyên từ `30` đến `730` (mặc định `180`).

**Response `200 OK`:**
```json
{
  "status": "ready",
  "model_version": "xgb-v20261201-110503",
  "algorithm": "xgboost_poisson",
  "trained_at": "2026-12-01T11:05:03.678716+00:00",
  "training_duration_ms": 2818,
  "training_data_source": "demo_dataset",
  "data_start_date": "2026-06-04",
  "data_end_date": "2026-11-30",
  "train_rows": 2375,
  "val_rows": 513,
  "test_rows": 513,
  "total_products": 19,
  "test_metrics": {
    "mae": 1.3522,
    "rmse": 1.8688,
    "mape_nonzero": 48.36,
    "wape": 44.67,
    "sample_count": 513,
    "nonzero_actual_count": 390,
    "zero_actual_count": 123
  },
  "baseline_ma7_metrics": {
    "mae": 1.4254,
    "rmse": 1.9597,
    "mape_nonzero": 55.03,
    "wape": 47.09,
    "sample_count": 513,
    "nonzero_actual_count": 390,
    "zero_actual_count": 123
  },
  "beats_baseline_ma7": true
}
```
- **Mã lỗi:** `422 Unprocessable Entity` (`code = "insufficient_data"`) nếu nguồn dữ liệu được chọn không đủ số ngày/giao dịch tối thiểu.

---

### 2.3. `GET /api/v1/training/status`
Truy vấn trạng thái hiện tại của mô hình (`untrained`, `training`, `ready`, `insufficient_data`, `error`) và metadata phiên bản gần nhất.

---

### 2.4. `POST /api/v1/forecast/predict`
Dự báo nhu cầu đệ quy từng ngày cho **một sản phẩm cụ thể** trong 7 hoặc 30 ngày tới, kèm chuỗi lịch sử 30 ngày gần nhất để vẽ biểu đồ.

**Request Body:**
```json
{
  "product_id": 5,
  "horizon_days": 7,
  "data_source": "auto"
}
```

**Response `200 OK` (Rút gọn):**
```json
{
  "model_version": "xgb-v20261201-110503",
  "training_data_source": "demo_dataset",
  "generated_at": "2026-12-01T11:10:00+00:00",
  "forecast": {
    "product_id": 5,
    "sku": "GEAR-LOGI-SL2",
    "product_name": "Chuột Gaming không dây Logitech G Pro X Superlight 2",
    "current_stock": 72,
    "min_stock": 5,
    "horizon_days": 7,
    "total_predicted_demand": 62.4,
    "avg_daily_demand": 8.91,
    "recent_avg_daily_sales": 10.79,
    "trend": "downward",
    "trend_pct": -17.4,
    "risk_level": "WARNING",
    "used_cold_start_fallback": false,
    "historical_series": [
      { "date": "2026-11-30", "actual_quantity": 11.0 }
    ],
    "forecast_series": [
      {
        "date": "2026-12-01",
        "horizon_day": 1,
        "predicted_quantity": 7.64,
        "lower_bound": 4.52,
        "upper_bound": 10.76,
        "confidence_note": "xgboost_recursive"
      }
    ]
  }
}
```
- **Mã lỗi:** `409 Conflict` nếu chưa huấn luyện mô hình; `404 Not Found` nếu `product_id` không tồn tại hoặc ngừng kinh doanh; `422` nếu `horizon_days` khác `7` hoặc `30`.

---

### 2.5. `POST /api/v1/forecast/batch`
Dự báo đồng loạt cho danh sách `product_ids` (hoặc toàn bộ sản phẩm đang kinh doanh khi `product_ids = null`).

**Request Body:**
```json
{
  "product_ids": null,
  "horizon_days": 30,
  "data_source": "auto"
}
```

---

### 2.6. `GET /api/v1/forecast/history`
Trả về nhật ký các yêu cầu dự báo gần nhất tại AI Service.
- **Query Params:** `limit` (`1..100`, mặc định `20`).

---

### 2.7. `GET /api/v1/evaluation/metrics`
Trả về báo cáo đánh giá độ chính xác đầy đủ của phiên bản mô hình hiện hành:
- Thông tin chia tập `split_info` (`train_start/end/rows`, `val_start/end/rows`, `test_start/end/rows`, `cv_mean_mae`, `validation_mae`).
- Bộ chỉ số `xgboost_metrics`, `baseline_ma7_metrics`, `baseline_lag7_metrics`.
- Trọng số đặc trưng `feature_importances`.
- Bảng đánh giá từng sản phẩm `per_product_metrics` và bảng đối chiếu từng ngày `comparison_table`.

---

### 2.8. `GET /api/v1/inventory/recommendations`
Tính toán điểm đặt hàng lại (`reorder_point`), tồn kho an toàn (`safety_stock`), số lượng đề xuất nhập (`recommended_import_quantity`) và phân loại cảnh báo (`CRITICAL`, `WARNING`, `NORMAL`, `OVERSTOCK`).

**Query Parameters:**
- `horizon_days`: `7` hoặc `30` (mặc định `7`).
- `lead_time_days`: `1..60` (tùy chọn, mặc định `5`).
- `safety_stock_days`: `0..30` (tùy chọn, mặc định `2`).
- `service_level_z`: `0.5..3.5` (tùy chọn, mặc định `1.65`).
- `overstock_days_threshold`: `15..365` (tùy chọn, mặc định `75`).
