    # Image uploads, auto-shrink and storage cleanup — design

Date: 2026-12-14 · Status: APPROVED by owner 2026-12-14; size caps set by owner 2026-12-14 (reviewed by builder check)

## Intent

The owner wants to upload images directly (not paste links) for categories and brands, and wants storage to stay
safe: every uploaded image on the platform must be small (≤ 500 KB for the four banner slots, ≤ 120 KB for everything else) and must be deleted from disk when it is
removed, replaced, or its record is deleted. Production is a cPanel shared host with a 128 MB PHP memory limit and
limited disk, so orphaned files and multi-MB phone photos are the real cost being removed.

## Goals

1. Category (`icon_url`, `banner_url`) and Brand (`logo_url`) forms get image uploads instead of link boxes.
2. Every image upload on the platform is auto-shrunk server-side to a per-slot size cap (owner chose auto-shrink over
   reject). Caps (owner, 2026-12-14): **500 KB** for large banner slots (home banner desktop + mobile, flash-sale
   banner, category banner); **120 KB** for everything else (product photos, category icon, brand logo, store logo).
3. Every uploaded image can be removed from its form, and the file is deleted from the `public` disk when:
   the image is removed from the field, replaced by another image, or its owning record is deleted.
4. A file is never deleted while another record still points to it.
5. Uploading is optional: every image slot also accepts a pasted web link instead (owner request, 2026-12-14).
6. **Deleting a photo always asks for confirmation** (owner request, 2026-12-14), and the file is removed from the
   server's storage (`storage/app/public` on the cPanel host, which `public/storage` links to).

## Non-goals

- No cleanup of files already orphaned on disk today (could be a later `artisan` command; not requested).
- No re-compression of images already stored.
- No change to images entered as web links (`http(s)://…`, `/…`, `data:`): they are not on our disk and are left
  alone by both shrinker and cleanup.
- CSV import (`ProductBulkImportService`) keeps accepting photo links; it does not download them.

## Anti-goals (would be a failure even if it "works")

- Deleting a file still used by another record (duplicated product, duplicated flash sale) → broken images.
- Deleting a file when the save that replaced it is rolled back → record points at a missing file.
- Uploads failing on the live host because of memory, or because WebP is unsupported there.
- Rejecting a normal phone photo because it is "too big".

## Constraints found in the code

- No image file is deleted anywhere today. Filament `FileUpload` does not delete the stored file on remove/replace.
- Upload fields today: `ProductForm` (product photos, repeater → `product_images.image_url`, 2 MB),
  `BannerForm::imageUpload()` (`banners.desktop_image_url` / `mobile_image_url`, 4 MB),
  `FlashSaleForm` (`flash_sales.banner_path`), `StoreSettings` page (`store_logo_path` key in store settings, 1 MB,
  SVG allowed). Category and Brand use plain `TextInput` link fields.
- **Shared paths:** `ProductDuplicationService` copies `image_url` to the copy's images; `FlashSaleLifecycleService::duplicate()`
  copies `banner_path`. Two records can point at one file.
- Products are hard-deleted (no `SoftDeletes`); `product_images` rows go via DB `cascadeOnDelete`, so no
  `ProductImage` model events fire on product delete.
- URL resolution already exists: `ProductImage::resolvePublicUrl()` (links pass through, paths → `Storage::disk('public')->url()`),
  reused by `Banner`. Storefront renders `$cat->icon_url` raw in `product-catalog.blade.php`.
- PHP GD with JPEG/PNG/WebP is available locally. No image package installed; no new dependency (owner's pick).
- Live host: 128 MB memory limit.

## Approaches considered

- **A. Built-in GD shrinker + model-level cleanup (chosen by owner).** One shared upload field factory that
  pre-resizes in the browser and shrinks on the server with GD; file cleanup lives on the models so it works from
  any delete path. No new dependency.
- B. Same, using `intervention/image` for shrinking. Slightly tidier code, adds a dependency for ~40 lines of GD. Rejected.
- C. Browser-only compression. Cannot guarantee the size caps (bypassable), fails the "storage safe" goal. Rejected.

## Design

### 1. Shrinker (server side)

**Single source of truth (owner request, 2026-12-14):** all compression lives in one reusable service, and every
slot's cap and max dimension is defined in one place (e.g. an `ImageSlot` enum or one config array). Forms only name
their slot; changing a size later is a one-line edit. No form or model carries its own compression logic.

A small service (e.g. `App\Services\Media\ImageShrinker`) that takes an uploaded image and a max dimension, and
returns bytes within the slot's size cap (500 KB or 120 KB, see Goals):

- Decode with GD (JPEG, PNG, WebP). Respect EXIF orientation for JPEGs.
- Scale down so the longest side ≤ the slot's max dimension (never upscale).
- Encode as WebP, starting at quality ~82 and stepping down (e.g. by 8) until within the cap; if still too big at the
  quality floor (~40), scale dimensions down ~15% and repeat.
- Preserve transparency (PNG logos/icons) — WebP supports alpha.
- If GD lacks WebP on the host, fall back to JPEG (transparency then flattened onto white).
- SVG (store logo only) is not rasterised: accepted as-is only if already within its 120 KB cap, otherwise a validation error.
- Free GD resources promptly; the browser pre-resize keeps decoded size small for the 128 MB limit.
- *(Builder call)* When the browser pre-resize is skipped (old browser, direct post), the server may get a full-size
  photo. Before decoding, read dimensions with `getimagesize`; raise `memory_limit` for the shrink step with
  `ini_set` (e.g. 256M, ignored silently if the host forbids it); reject only images above ~50 megapixels with a clear
  "photo is too large, please resize" message. Normal phone photos (12–24 MP) always pass.
- *(Builder call)* HEIC/HEIF is not accepted (GD cannot read it, and no new dependency): the field shows "Please upload
  JPG, PNG or WebP". iPhones convert to JPEG on upload through Safari and the iOS file picker, so this rarely bites.

Slot max dimensions (builder may tune): product photo 1000 px, banner desktop 1920 px, banner mobile 1080 px,
flash-sale banner 1920 px, category banner 1600 px, category icon 800 px (it renders as a photo tile in the
homepage grid), brand logo / store logo 512 px.

### 2. Shared upload field

One factory (e.g. a static helper returning a configured `FileUpload`) used by **all six** forms, replacing the
per-form config:

- `public` disk, per-type directory (`products`, `banners`, `flash-sales`, `brand` for store logo, `categories`, `brands`).
- Accepts JPEG/PNG/WebP (plus SVG only where explicitly enabled — store logo).
- Browser pre-resize to the slot max dimension (Filament/FilePond image resize options) so uploads are small in transit.
- Upload input limit raised to a size a phone photo fits under (e.g. 8 MB); the stored result is always within the slot's cap.
- On save, the file is passed through the shrinker and stored with a `.webp` (or `.jpg`) name.
- Keeps the existing behaviour that previews link-based values (`getUploadedFileUsing` for URLs), so old
  `https://…` category/brand values still show and save untouched.
- Removable (Filament's remove button) everywhere; helper text states "Large photos are shrunk automatically".
- **Upload or link (owner request).** Every image slot (all six forms, including each product photo in the repeater)
  lets the user either upload a file or paste a link, using a small "Upload / Link" switch that shows one input or the
  other. Both write to the same column: a stored path for uploads, the URL for links. The link input validates an
  `https://` (or `http://`) URL, max 2048 chars. An existing value opens on the matching side (link values on "Link").
  Links are never shrunk and never deleted from disk. Switching an uploaded image to a link counts as replacing it, so
  the old uploaded file is cleaned up. Exact Filament mechanics left to the builder.

### 2b. Confirmation before deleting

- Record deletes (product, banner, flash sale, category, brand, seller, and bulk deletes) already use Filament
  delete actions; each must show a confirmation whose text says the images will be permanently deleted.
- Removing a single photo inside a form: the product photo repeater's delete action uses `requiresConfirmation()`
  ("Delete this photo? It is permanently removed when you save."). For single-image fields (banner, logo, icon,
  flash-sale banner, category banner), the remove/replace is staged and only takes effect on Save; Cancel keeps the
  old image. When a save would delete one or more stored images, the save asks for confirmation first, listing how
  many images will be permanently deleted. Exact Filament mechanics left to the builder.
- No file is deleted from disk until the confirmed save/delete has committed.

### 3. Model-level cleanup

One trait (e.g. `DeletesStoredImages`) declaring which attributes hold image paths, applied to `Category`
(`icon_url`, `banner_url`), `Brand` (`logo_url`), `ProductImage` (`image_url`), `Banner` (`desktop_image_url`,
`mobile_image_url`), `FlashSale` (`banner_path`):

- On `updated`: for each image attribute that changed, the **old** value is a candidate for deletion.
- On `deleted`: every non-empty image attribute is a candidate.
- `Product` `deleting`: collect its images' paths before the DB cascade removes the rows, and treat them as candidates.
- *(Builder call)* Seller/user deletion: `products.seller_id` cascades in the DB, so deleting a user removes their
  products without model events. Add the same photo collection to the user (and seller profile, if it cascades
  products) `deleting` path so those files are cleaned up too.
- Store logo: `StoreSettings` save treats the previous `store_logo_path` as a candidate when it changes.
- A candidate is deleted only if: it is a local path (not a link), it exists on the `public` disk, and **no row in
  any registered image column** (all the columns above plus the `store_logo_path` setting) still references it.
- Deletion runs **after the DB transaction commits** (`DB::afterCommit` / after-commit callback), so a rolled-back
  save never loses its file.
- Deletion failures are logged, never thrown — a missing file must not block a save or delete.

### 4. Display

- `Category` and `Brand` get URL accessors using the existing `resolvePublicUrl()` (paths → disk URL, links pass
  through); storefront views switch from raw `icon_url` to the accessor.
- Columns keep their names; no migration.

## Tests (feature)

- Shrinker: a large JPEG and a large transparent PNG come out within their cap (120 / 500 KB) and max dimension, PNG keeps alpha.
- Each form stores a shrunk file within that slot's cap for categories, brands, product photos, banners, flash sales, store logo.
- Replace and remove delete the old file; record delete deletes its files; product delete deletes its photo files.
- Shared file survives: duplicate a product (and a flash sale), delete one → file still exists; delete both → gone.
- Link values (`https://…`) are never deleted and still display.
- Rolled-back transaction does not delete the old file.

## Left to the builder

- Exact class/trait names and locations (follow sibling conventions).
- Exact quality/dimension steps, as long as the per-slot size caps and slot dimensions hold.
- Whether Filament bulk delete actions fire model events per record (verify; if not, make them).
- Filament 5 API specifics for hooking the shrink step into `FileUpload` (check `search-docs`).
