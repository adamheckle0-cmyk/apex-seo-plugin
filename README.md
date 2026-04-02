# Apex SEO — WordPress Plugin

Expose Elementor page data via a secure REST API so your **Next.js app** (or any external service) can read, create, and update Elementor pages and templates programmatically.

---

## Installation

1. Upload the `apex-seo` folder to `/wp-content/plugins/`
2. Activate the plugin in **WordPress Admin → Plugins**
3. Go to **Settings → Apex SEO**
4. Click **Generate Key**, give it a label (e.g. `Next.js Production`), and copy the key — **it's shown only once**
5. Add the key to your Next.js `.env`:
   ```
   ECA_API_KEY=eca_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
   ECA_WP_URL=https://your-wordpress-site.com
   ```

---

## API Reference

**Base URL:** `https://your-site.com/wp-json/eca/v1`  
**Auth header:** `X-ECA-API-Key: <your-key>` (required on all endpoints except `/health`)

---

### Health Check
```
GET /health
```
No auth required. Use this to verify the plugin is active.

---

### Pages

#### List Elementor pages
```
GET /pages
GET /pages?per_page=20&status=publish&search=about
```

#### Get a page (with full Elementor JSON)
```
GET /pages/{id}
```

**Response includes:**
- `elementor_data` — parsed JSON array (the full widget tree)
- `elementor_data_raw` — original string (useful for diffing)
- `page_settings` — Elementor page-level settings
- `edit_url` — direct link to the Elementor editor

#### Create a page
```
POST /pages
Content-Type: application/json

{
  "title": "My New Page",
  "status": "draft",
  "slug": "my-new-page",
  "template_id": 123        // optional: clone from a saved Elementor template
}
```

#### Update a page
```
PUT /pages/{id}
Content-Type: application/json

{
  "title": "Updated Title",
  "status": "publish",
  "elementor_data": [ ...elementor widget tree... ]
}
```

#### Inject content into specific widgets
This is the primary endpoint for your use case — Claude generates content, you inject it into matching widgets without replacing the whole page layout.

```
POST /pages/{id}/inject
Content-Type: application/json

{
  "injections": [
    {
      "target_type": "heading",
      "settings": { "title": "AI-generated heading" }
    },
    {
      "target_type": "text-editor",
      "settings": { "editor": "<p>AI-generated body copy.</p>" }
    },
    {
      "target_id": "abc123f",
      "settings": { "title": "Only this specific widget" }
    }
  ]
}
```

**Injection rules:**
- `target_type` matches all widgets of that Elementor widget type on the page
- `target_id` matches the specific widget by its Elementor ID (visible in the JSON)
- Both can be used in the same `injections` array
- `settings` keys depend on the widget type (see Widget Settings Reference below)

**Response includes a `report` field:**
```json
{
  "report": [
    { "injection": { "target_type": "heading", ... }, "matched": 2 }
  ]
}
```

#### Flush page cache
Call this after updates to ensure the front end reflects changes immediately.
```
POST /pages/{id}/flush-cache
```

---

### Templates

#### List saved Elementor templates
```
GET /templates
```

#### Get a template (with Elementor JSON)
```
GET /templates/{id}
```
Use this to inspect a template's widget tree before cloning or injecting.

---

### Global Cache
```
POST /flush-cache
```
Clears all Elementor CSS cache site-wide.

---

## Next.js Integration

### Service file: `lib/elementor-api.ts`

```typescript
const BASE_URL = process.env.ECA_WP_URL + '/wp-json/eca/v1';
const API_KEY  = process.env.ECA_API_KEY!;

const headers = {
  'Content-Type':  'application/json',
  'X-ECA-API-Key': API_KEY,
};

// ── Types ──────────────────────────────────────────────────────────────────

export interface ElementorPage {
  id:               number;
  title:            string;
  slug:             string;
  status:           string;
  url:              string;
  modified:         string;
  elementor_data:   ElementorElement[];
  page_settings:    Record<string, unknown>;
  edit_url:         string;
}

export interface ElementorElement {
  id:          string;
  elType:      'section' | 'column' | 'widget' | 'container';
  widgetType?: string;
  settings:    Record<string, unknown>;
  elements:    ElementorElement[];
}

export interface Injection {
  target_type?: string;   // e.g. 'heading', 'text-editor', 'image'
  target_id?:   string;   // specific widget ID
  settings:     Record<string, unknown>;
}

// ── API calls ──────────────────────────────────────────────────────────────

export async function listPages(params?: { per_page?: number; status?: string; search?: string }) {
  const qs = new URLSearchParams(params as Record<string, string>).toString();
  const res = await fetch(`${BASE_URL}/pages${qs ? '?' + qs : ''}`, { headers });
  const json = await res.json();
  return json.data as ElementorPage[];
}

export async function getPage(id: number): Promise<ElementorPage> {
  const res  = await fetch(`${BASE_URL}/pages/${id}`, { headers });
  const json = await res.json();
  return json.data as ElementorPage;
}

export async function createPage(params: {
  title: string;
  status?: string;
  slug?: string;
  template_id?: number;
}): Promise<ElementorPage> {
  const res  = await fetch(`${BASE_URL}/pages`, { method: 'POST', headers, body: JSON.stringify(params) });
  const json = await res.json();
  return json.data as ElementorPage;
}

export async function updatePage(id: number, params: {
  title?:          string;
  status?:         string;
  elementor_data?: ElementorElement[];
}): Promise<ElementorPage> {
  const res  = await fetch(`${BASE_URL}/pages/${id}`, { method: 'PUT', headers, body: JSON.stringify(params) });
  const json = await res.json();
  return json.data as ElementorPage;
}

export async function injectContent(id: number, injections: Injection[]) {
  const res  = await fetch(`${BASE_URL}/pages/${id}/inject`, {
    method: 'POST', headers, body: JSON.stringify({ injections }),
  });
  const json = await res.json();
  return json.data;
}

export async function flushPageCache(id: number) {
  const res  = await fetch(`${BASE_URL}/pages/${id}/flush-cache`, { method: 'POST', headers });
  return (await res.json()).data;
}

export async function listTemplates() {
  const res  = await fetch(`${BASE_URL}/templates`, { headers });
  const json = await res.json();
  return json.data;
}
```

### Example: Claude generates content → inject into page

```typescript
// app/api/generate-content/route.ts (Next.js App Router)
import Anthropic from '@anthropic-ai/sdk';
import { injectContent, flushPageCache } from '@/lib/elementor-api';

const anthropic = new Anthropic();

export async function POST(req: Request) {
  const { pageId, topic } = await req.json();

  // 1. Generate content with Claude
  const response = await anthropic.messages.create({
    model: 'claude-sonnet-4-20250514',
    max_tokens: 1024,
    messages: [{
      role: 'user',
      content: `Write a compelling heading and two paragraphs about: ${topic}.
      Respond in JSON: { "heading": "...", "body": "<p>...</p><p>...</p>" }`
    }],
  });

  const content = JSON.parse(response.content[0].text);

  // 2. Inject into the Elementor page
  const result = await injectContent(pageId, [
    { target_type: 'heading',     settings: { title:  content.heading } },
    { target_type: 'text-editor', settings: { editor: content.body } },
  ]);

  // 3. Clear cache so changes are live
  await flushPageCache(pageId);

  return Response.json({ success: true, report: result.report });
}
```

---

## Widget Settings Reference

Common Elementor widget types and the `settings` keys you can inject into:

| Widget Type | Key(s) |
|---|---|
| `heading` | `title`, `header_size` (h1–h6), `align` |
| `text-editor` | `editor` (HTML string) |
| `image` | `image` (`{ url, id }`), `caption`, `alt` |
| `button` | `text`, `link` (`{ url, is_external }`), `align` |
| `icon-list` | `icon_list` (array of `{ text, link }`) |
| `testimonial` | `testimonial_content`, `testimonial_name`, `testimonial_job` |
| `video` | `youtube_url` or `vimeo_url`, `link` |
| `text-path` | `text`, `path` |
| `html` | `html` (raw HTML string) |

To discover keys for any widget, call `GET /pages/{id}` and inspect the `settings` object on any widget in `elementor_data`.

---

## Security Notes

- API keys are stored as **bcrypt hashes** in the database — even a DB breach won't expose keys
- The plain-text key is shown **only once** at generation time
- Revoke keys immediately from **Settings → Apex SEO** if compromised
- For extra security, consider restricting REST API access by IP at the server/nginx level
- This plugin does not expose any endpoints without authentication (except `/health`)
