<div align="center">
  <h1>🛍️ Gesi Fresh Shopee — Seller Dashboard &amp; HPP Pricing API</h1>
  <p><strong>Laravel 13 REST API Backend for Shopee Seller Operations, Fee Drift Monitoring &amp; Margin Calculation</strong></p>

  <p>
    <img src="https://img.shields.io/badge/Framework-Laravel%2013-FF2D20?style=flat-square&logo=laravel" alt="Laravel 13" />
    <img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php" alt="PHP 8.3+" />
    <img src="https://img.shields.io/badge/Database-PostgreSQL-336791?style=flat-square&logo=postgresql" alt="PostgreSQL" />
    <img src="https://img.shields.io/badge/Auth-Laravel%20Sanctum-4F46E5?style=flat-square&logo=laravel" alt="Sanctum" />
  </p>
</div>

---

> **Project Status:** Pre-Production / R&amp;D Prototype (Shopee Open Platform Sandbox ready, prior to live commercial deployment).

## ✨ Key Capabilities

- **Shopee Open Platform Integration:** OAuth status check, token refresh, shop branding management, and incoming Shopee webhook handler (`POST /api/webhooks/shopee`).
- **Product, Variant & HPP Pricing Engine:** Sync product catalog, update per-variant HPP (Cost of Goods Sold), stock, pricing schemas, and apply calculated target margins.
- **Pricing Calculator & Fee Drift Alerts:** Simulate selling prices against marketplace fee configurations, detect marketplace fee drift, and apply or dismiss drift alerts.
- **Order Fulfillment & Operational Expenses:** Order synchronization, internal status workflow, shipment dispatch & shipping label retrieval, plus expense tracking and strategy analytics (`/api/analytics/strategy`).

---

## 🚀 Local Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve
```
