# TechStore AI Service (Demand Forecasting & Inventory Recommendation)

Microservice Python độc lập sử dụng **FastAPI + XGBoost Regressor** phục vụ dự báo nhu cầu bán hàng (7 ngày & 30 ngày) và đề xuất nhập kho an toàn cho hệ thống thương mại điện tử **TechStore**.

## 1. Khởi chạy trên môi trường Local (CPU)

```bash
cd ai-service

# Tạo môi trường ảo Python 3.10+
python -m venv .venv

# Kích hoạt môi trường ảo (Windows PowerShell)
.\.venv\Scripts\Activate.ps1
# Hoặc trên Linux/macOS: source .venv/bin/activate

# Cài đặt thư viện
pip install -r requirements.txt

# Tạo file cấu hình môi trường
cp .env.example .env

# Khởi động FastAPI Server tại cổng 8001
uvicorn app.main:app --reload --host 127.0.0.1 --port 8001
```

## 2. Chạy bộ kiểm thử tự động (Pytest)

```bash
cd ai-service
.\.venv\Scripts\pytest -v
```

## 3. Các Endpoint API

- `GET /health`: Kiểm tra trạng thái AI Service và kết nối Database (Public).
- `POST /api/v1/training/train`: Huấn luyện mô hình XGBoost (`X-AI-Service-Token`).
- `GET /api/v1/training/status`: Trạng thái và thông tin phiên bản mô hình (`X-AI-Service-Token`).
- `POST /api/v1/forecast/predict`: Dự báo nhu cầu cho 1 sản phẩm (`X-AI-Service-Token`).
- `POST /api/v1/forecast/batch`: Dự báo hàng loạt sản phẩm (`X-AI-Service-Token`).
- `GET /api/v1/forecast/history`: Lịch sử các lần chạy dự báo (`X-AI-Service-Token`).
- `GET /api/v1/evaluation/metrics`: Chỉ số đánh giá MAE, RMSE, Safe MAPE, WAPE & Baseline (`X-AI-Service-Token`).
- `GET /api/v1/inventory/recommendations`: Đề xuất số lượng nhập kho & phân loại rủi ro (`X-AI-Service-Token`).
