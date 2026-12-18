# StorageKeys Customer App: Images API

For the mobile app developer · 18 December 2026 · Live on storagekeys.com

The photos in the app design now come from the server. Staff set them in the admin panel (**Warehouse → App Images**). The app reads them from three booking endpoints it already calls. There are no new endpoints, only new fields.

The full API guide (v1.8, section 14.1) covers the same fields.

## Where each image goes

| Screen in the design | Field | Endpoint |
| --- | --- | --- |
| Sign in / Create account: orange gradient behind the logo | `images.login_background` | `GET /booking/config` |
| Home: photo on the "Need more space?" card | `images.home_banner` | `GET /booking/config` |
| Choose the type of storage: "Storage Unit" card | `images.type_unit` | `GET /booking/config` |
| Choose the type of storage: "Locker" card | `images.type_locker` | `GET /booking/config` |
| Choose a warehouse: photo on each warehouse card | `image_url` | `GET /booking/warehouses` |
| Select a floor: photo on each floor card | `image_url` | `GET /booking/warehouses/{id}/floors` |

## Basics

| Item | Value |
| --- | --- |
| Base URL | `https://storagekeys.com/customer-api` |
| Headers | `Accept: application/json` |
| Token | Not needed. These three endpoints are public, so the sign-in screen can load its background before the user signs in. A valid token may be sent; it changes nothing. |
| Image URLs | Full `https://` URLs. Load them as they are; do not build URLs yourself. |
| Formats | JPG or PNG, up to 1600 px on the longest side |

## 1. `GET /booking/config`

The new `images` object holds the four fixed screens.

```json
{
  "currency": "AED",
  "payment_methods": ["card"],
  "images": {
    "login_background": "https://storagekeys.com/sk-assets/app/login-gradient.jpg",
    "home_banner": "https://storagekeys.com/sk-assets/app/home-banner.jpg",
    "type_unit": "https://storagekeys.com/storage/uploads/app-images/type_unit-a1B2c3D4.jpg",
    "type_locker": "https://storagekeys.com/sk-assets/app/type-locker.jpg"
  },
  "terms": { "version": "42-20261211102108", "html": "<p>…</p>" }
}
```

(Other config fields are shortened here; they have not changed.)

- These four are **never `null`**. Until staff upload a photo, the server returns the image from the design.
- When staff upload a new photo, its URL changes (for example `/storage/uploads/app-images/type_unit-a1B2c3D4.jpg`). A changed URL means a new photo.

## 2. `GET /booking/warehouses`

`image_url` is the photo on the warehouse card. Before this update it was always `null`.

```json
{
  "data": [
    {
      "id": 62,
      "name": "Sharjah Warehouse",
      "location": "Industrial Area 13, Sharjah",
      "total_sqft": 1840,
      "available_sqft": 1325,
      "availability_percent": 72,
      "available_units": 24,
      "image_url": "https://storagekeys.com/storage/uploads/app-images/warehouse-62-Xy12Ab34.jpg",
      "active": true
    }
  ]
}
```

- `image_url` is `null` while no photo has been uploaded for that warehouse. Show a grey placeholder (the design's `#F4F5F7` box) instead of an empty space.

## 3. `GET /booking/warehouses/{id}/floors`

New field `image_url`: the photo on the floor card. `type` (`unit` or `locker`) is optional, as before.

```json
{
  "data": [
    {
      "key": "62",
      "name": "Ground Floor",
      "description": "Drive-up loading",
      "image_url": "https://storagekeys.com/storage/uploads/app-images/floor-62-Qw98Er76.jpg",
      "rate_per_sqft_month": 20,
      "available_units": 3,
      "total_units": 3,
      "available_sqft": 100
    }
  ]
}
```

- `image_url` is `null` while no photo has been uploaded for that floor. Show the same placeholder.

## What to do in the app

1. Replace the image files bundled for these screens with the URLs above. Keep a bundled copy of the login gradient as a fallback for when the device is offline.
2. Load `GET /booking/config` when the app starts, and cache the image URLs with the rest of the config. Use the cached copy until the next start.
3. Cache the images by URL. A photo is replaced with a new URL, so you never need to clear the cache by hand.
4. Treat `image_url: null` on warehouses and floors as "no photo yet", not as an error.
5. Images are shown with `object-fit: cover` in the design (cropped to fill the card), so photos of any shape fit.

## Quick test

```bash
curl -s -H "Accept: application/json" https://storagekeys.com/customer-api/booking/config
curl -s -H "Accept: application/json" https://storagekeys.com/customer-api/booking/warehouses
curl -s -H "Accept: application/json" "https://storagekeys.com/customer-api/booking/warehouses/11/floors?type=unit"
```

In the floors request, `11` is a warehouse `id` from the warehouses response; the live warehouses are currently 11 and 12.
