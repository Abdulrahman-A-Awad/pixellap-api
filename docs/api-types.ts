/**
 * Pixellap public API v1 — response types.
 *
 * Source of truth: pixellap-api (app/Http/Resources/V1). Copy this file into the
 * Next.js app unchanged; update it here whenever a resource changes. See docs/API.md.
 *
 * Conventions:
 *  - Every string is already in the requested locale (missing Arabic falls back to English).
 *  - `Html` = sanitised HTML from the admin rich editor. `PlainText` = plain text where
 *    paragraphs are separated by a blank line ("\n\n").
 *  - Dates are ISO 8601 strings with offset, e.g. "2026-11-13T16:04:26+04:00".
 *  - Hidden rows never appear. Lists are already in display order.
 */

export type Locale = 'en' | 'ar';

/** Alias for documentation only. */
export type Html = string;
export type PlainText = string;
export type IsoDate = string;

/* ───────────────────────────── Envelope & errors ───────────────────────────── */

export interface ApiMeta {
  locale: Locale;
  /** When this payload was generated (responses are cached server-side for up to 1 hour). */
  generated_at: IsoDate;
}

export interface ApiEnvelope<T> {
  data: T;
  meta: ApiMeta;
}

/** 401 (bad site key), 404, 429 and 5xx bodies. */
export interface ApiError {
  message: string;
}

/** 422 body. `message` is the first error (+ a localised "and N more" suffix). */
export interface ApiValidationError extends ApiError {
  errors: Partial<Record<keyof ContactPayload, string[]>>;
}

/* ───────────────────────────────── Shared ─────────────────────────────────── */

export interface MediaAsset {
  /** Absolute URL of the original file. */
  url: string;
  mime: string;
  /** Pixel size of raster images; null for SVG/video or when unknown. */
  width: number | null;
  height: number | null;
  /** Owner's title (or client name) in the current locale; may be "". */
  alt: string;
  /** WebP renditions (400 / 1024 / 1920 px wide). null for SVG and video. */
  conversions: { thumb: string; md: string; lg: string } | null;
}

export interface Link {
  label: string;
  /** Relative path ("/contact"), hash ("#reel") or absolute URL — as typed in the admin. */
  url: string;
}

export interface Seo {
  /** null → fall back to Site.settings.seo_default_title. */
  title: string | null;
  /** null → fall back to Site.settings.seo_default_description. */
  description: string | null;
}

export interface Faq {
  id: number;
  question: string;
  answer: Html;
}

/* ────────────────────────────────── /site ─────────────────────────────────── */

/** Week day keys, Monday first. */
export type WeekDay = 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat' | 'sun';

export interface BusinessHours {
  /** Working days in week order; [] = no status shown. */
  days: WeekDay[];
  /** "HH:MM" (24 h), close is always after open. */
  open: string;
  close: string;
  /** IANA zone the times are in (Asia/Dubai). */
  timezone: string;
}

export interface SiteSettings {
  /** Localized brand name ("Pixellap" / "بكسل لاب"): <title>, OG site_name, JSON-LD, footer, WhatsApp chat. */
  site_name: string;
  /** Also the home hero headline (the hero has no title of its own). */
  tagline: string;
  /** YouTube, Vimeo or direct .mp4 URL; "" when not set. */
  showreel_url: string;
  email: string;
  phone: string;
  /** International format, digits (wa.me link: `https://wa.me/${digits}`). */
  whatsapp: string;
  address: string;
  /** Google Maps embed src; "" when not set. */
  map_embed_url: string;
  working_hours: string;
  /** Structured opening hours for the live "Open now / Closed" status (display text = working_hours). Null when unset/invalid. */
  business_hours: BusinessHours | null;
  vat_number: string;
  response_time: string;
  /** Profile URLs; "" when not set. */
  socials: {
    facebook: string;
    instagram: string;
    linkedin: string;
    tiktok: string;
    youtube: string;
    x: string;
    behance: string;
    snapchat: string;
  };
  seo_default_title: string;
  seo_default_description: string;
  /** Absolute URL of the default social sharing image (1200×630), or null when not uploaded. */
  og_image: string | null;
}

export interface NavCategory {
  slug: string;
  title: string;
  sort: number;
}

/** Home page showreel (Settings → Showreel). All URLs are null unless `enabled`. */
export interface Showreel {
  /** Switched on in the admin AND processed: render the section. */
  enabled: boolean;
  title: string | null;
  subtitle: string | null;
  /** Seconds. */
  duration: number | null;
  /** WebP still (the teaser's first frame). */
  poster: string | null;
  /** Muted 15 s loop, ≤ 1280 px, ≤ 4 MB (no audio track). List WebM first in <source>. */
  teaser: { mp4: string | null; webm: string | null };
  /** Full film with sound (H.264 + AAC, faststart): 720p for phones / slow connections, else 1080p. */
  full: { '1080p': string | null; '720p': string | null };
  /** Site settings showreel link when it is YouTube / Vimeo ("Watch on YouTube"); independent of `enabled`. */
  youtube_url: string | null;
}

export interface Site {
  settings: SiteSettings;
  /** Flat map of interface strings, e.g. { "nav.services": "Services", "form.success": "…" }. */
  ui_strings: Record<string, string>;
  nav: {
    categories: NavCategory[];
    /** false while no project is visible: hide "Our work" (nav, home section, category rows) and noindex /work. */
    has_work: boolean;
  };
  showreel: Showreel;
  locales: Locale[];
}

export type SiteResponse = ApiEnvelope<Site>;

/* ────────────────────────────────── /home ─────────────────────────────────── */

export type HomeSectionKey =
  | 'hero'
  | 'stats'
  | 'services'
  | 'work'
  | 'process'
  | 'clients'
  | 'about'
  | 'faq'
  | 'contact_cta';

/** Fields every section carries. Unused fields for a section are always null. */
interface HomeSectionBase<K extends HomeSectionKey> {
  key: K;
  /** every section except hero and contact_cta */
  eyebrow: string | null;
  title: string | null;
  subtitle: PlainText | null;
  /** hero, services, work, about, contact_cta */
  cta: Link | null;
  /** hero only */
  cta2: Link | null;
  /** about only */
  image: MediaAsset | null;
}

export interface HomeStat {
  value: number;
  prefix: string | null;
  suffix: string | null;
  label: string;
}

export interface HomeCategoryCard {
  slug: string;
  title: string;
  excerpt: string;
  icon: MediaAsset | null;
  cover: MediaAsset | null;
  /** Titles of the category's visible services (for tags). */
  services: string[];
}

export interface ProcessStep {
  title: string;
  description: PlainText;
}

export interface ClientLogo {
  name: string;
  url: string | null;
  logo: MediaAsset | null;
}

/** One orientation of the hero loop video: absolute URLs, null when not uploaded. */
export interface HeroLoopVideo {
  /** video/webm — list first in <source>. */
  webm: string | null;
  /** video/mp4 (H.264) — fallback <source>. */
  mp4: string | null;
  /** First frame (webp/jpeg/png): the video poster and the static hero. */
  poster: string | null;
}

export interface HeroMedia {
  /** Desktop / landscape. */
  wide: HeroLoopVideo;
  /** Phones / portrait. */
  vertical: HeroLoopVideo;
}

/**
 * Hero: `eyebrow` and `title` are always null (the H1 is `settings.tagline`). `cta2` is a normal
 * link (default "Explore our services" → /services); the reel button is separate and automatic
 * (shown when `settings.showreel_url` is set, label = ui string `actions.watch_reel`).
 */
export interface HeroSection extends HomeSectionBase<'hero'> {
  media: HeroMedia;
}
export type AboutSection = HomeSectionBase<'about'>;
export interface StatsSection extends HomeSectionBase<'stats'> {
  items: HomeStat[];
}
export interface ServicesSection extends HomeSectionBase<'services'> {
  categories: HomeCategoryCard[];
}
/** "Selected work": up to 6 featured projects; `cta` defaults to "View all work" → /work. Hidden on the site when empty. */
export interface WorkSection extends HomeSectionBase<'work'> {
  projects: ProjectCard[];
}
export interface ProcessSection extends HomeSectionBase<'process'> {
  steps: ProcessStep[];
}
export interface ClientsSection extends HomeSectionBase<'clients'> {
  items: ClientLogo[];
}
export interface FaqSection extends HomeSectionBase<'faq'> {
  faqs: Faq[];
}
export interface ContactCtaSection extends HomeSectionBase<'contact_cta'> {
  response_time: string | null;
  whatsapp: string | null;
}

/** Discriminated by `key`. Only visible sections, in display order. */
export type HomeSection =
  | HeroSection
  | StatsSection
  | ServicesSection
  | WorkSection
  | ProcessSection
  | ClientsSection
  | AboutSection
  | FaqSection
  | ContactCtaSection;

export type HomeResponse = ApiEnvelope<HomeSection[]>;

/* ─────────────────────────────── /pages/{key} ─────────────────────────────── */

export type PageKey = 'about' | 'services' | 'contact' | 'work';

export type PageBlockType = 'text' | 'image_text' | 'mission_vision' | 'values' | 'cta';

interface PageBlockBase<T extends PageBlockType> {
  id: number;
  type: T;
  title: string | null;
}

export interface PageBlockItem {
  title: string;
  text: PlainText;
}

export interface TextBlock extends PageBlockBase<'text'> {
  body: PlainText | null;
}
export interface CtaBlock extends PageBlockBase<'cta'> {
  body: PlainText | null;
}
export interface ImageTextBlock extends PageBlockBase<'image_text'> {
  body: PlainText | null;
  image: MediaAsset | null;
}
/** Exactly 2 items (mission, vision). */
export interface MissionVisionBlock extends PageBlockBase<'mission_vision'> {
  items: PageBlockItem[];
}
/** 1–6 items. */
export interface ValuesBlock extends PageBlockBase<'values'> {
  items: PageBlockItem[];
}

/** Discriminated by `type`. */
export type PageBlock = TextBlock | CtaBlock | ImageTextBlock | MissionVisionBlock | ValuesBlock;

export interface Page {
  key: PageKey;
  title: string;
  subtitle: PlainText | null;
  seo: Seo;
  hero: MediaAsset | null;
  /** Visible blocks in display order. */
  blocks: PageBlock[];
  updated_at: IsoDate | null;
}

export type PageResponse = ApiEnvelope<Page>;

/* ─────────────────────────── /service-categories ──────────────────────────── */

export interface ServiceCategory {
  slug: string;
  title: string;
  excerpt: string;
  /** SVG */
  icon: MediaAsset | null;
  cover: MediaAsset | null;
  /** Number of visible services. */
  services_count: number;
}

export type ServiceCategoriesResponse = ApiEnvelope<ServiceCategory[]>;

/** A service as a light row (GET /service-categories?include=services). */
export interface ServiceRow {
  id: number;
  title: string;
  /** First sentence of the description, plain text, at most 140 characters. */
  short: string;
  /** In-page id of the service card on the category page: /services/{slug}#{anchor}. */
  anchor: string;
}

/** GET /service-categories?include=services: a category with its rich description, video and services. */
export interface ServiceCategoryWithServices extends ServiceCategory {
  /** HTML (rich editor). */
  description: string;
  hero_video: MediaAsset | null;
  services: ServiceRow[];
}

export type ServiceCategoriesWithServicesResponse = ApiEnvelope<ServiceCategoryWithServices[]>;

export interface Service {
  id: number;
  /** Stable in-page id of the service card (slugified English title, unique in the category). */
  anchor: string;
  title: string;
  description: PlainText;
  features: string[];
  icon: MediaAsset | null;
  image: MediaAsset | null;
}

export interface ServiceCategoryDetail {
  slug: string;
  title: string;
  excerpt: string;
  description: Html;
  seo: Seo;
  icon: MediaAsset | null;
  cover: MediaAsset | null;
  hero_video: MediaAsset | null;
  services: Service[];
  faqs: Faq[];
  /** "Work from this service": up to 6 visible projects of this category ([] = hide the row). */
  projects: ProjectCard[];
  updated_at: IsoDate | null;
}

export type ServiceCategoryResponse = ApiEnvelope<ServiceCategoryDetail>;

/* ──────────────────────────────── /projects ───────────────────────────────── */

/** A project photo: MediaAsset + inline blur placeholder, 2560 px rendition and caption. */
export interface ProjectImage extends MediaAsset {
  /** 2560 px WebP for the lightbox (gallery); falls back to lg / the original. */
  xl: string;
  /** Tiny blurred WebP as a `data:` URI (~0.5 KB) for `placeholder="blur"`; null until generated. */
  placeholder: string | null;
  /** Per-photo caption (gallery) in the current locale; null when empty. */
  caption: string | null;
}

/** A project as a card: /projects, home "Selected work", category pages, related projects. */
export interface ProjectCard {
  slug: string;
  title: string;
  summary: string | null;
  category: { slug: string; title: string } | null;
  /** Client name (visible clients only). */
  client: string | null;
  year: number | null;
  is_featured: boolean;
  cover: ProjectImage | null;
  photos_count: number;
  videos_count: number;
  /** First uploaded short clip: a muted hover preview. */
  preview: { url: string; mime: string } | null;
}

export type ProjectVideoProvider = 'youtube' | 'vimeo' | 'file';

export interface ProjectVideo {
  id: number;
  provider: ProjectVideoProvider;
  title: string | null;
  /** youtube / vimeo: canonical watch URL (build the privacy-friendly embed from it). null for files. */
  url: string | null;
  /** file: the uploaded clip (MP4 / WebM). null for links. */
  file: { url: string; mime: string } | null;
  /** youtube / vimeo: downloaded thumbnail; file: its poster. */
  thumbnail: MediaAsset | null;
}

/** GET /projects?category=&type=photo|video&page= */
export interface ProjectsPage {
  items: ProjectCard[];
  page: number;
  /** 12 */
  per_page: number;
  total: number;
  last_page: number;
  /** Over EVERY visible project (not the filter): the /work hero line. */
  totals: { projects: number; photos: number; videos: number };
}

export type ProjectsResponse = ApiEnvelope<ProjectsPage>;

export interface ProjectDetail extends ProjectCard {
  description: Html | null;
  seo: Seo;
  /** Sub-services in display order; link to /services/{category.slug}#{anchor}. */
  services: { title: string; anchor: string }[];
  /** Gallery in the editor's order. */
  gallery: ProjectImage[];
  /** Links and uploaded clips in the editor's order. */
  videos: ProjectVideo[];
  /** 1200×630 JPG crop of the cover for link previews; null without a cover. */
  og_image: string | null;
  /** Up to 3 other projects of the same category. */
  related: ProjectCard[];
  /** The next project in display order (wraps around); null when it is the only one. */
  next: { slug: string; title: string; cover: ProjectImage | null } | null;
  updated_at: IsoDate | null;
}

export type ProjectResponse = ApiEnvelope<ProjectDetail>;

/* ──────────────────────────────── /sitemap ────────────────────────────────── */

export interface SitemapEntry {
  /** "/en", "/ar/about", "/en/services/brand-identity-design", "/ar/work", "/en/work/{slug}", … */
  path: string;
  locale: Locale;
  updated_at: IsoDate | null;
}

export type SitemapResponse = ApiEnvelope<SitemapEntry[]>;

/* ──────────────────────────────── /contact ────────────────────────────────── */

export interface ContactPayload {
  /** required, max 120 */
  name: string;
  /** required, RFC email, max 190 */
  email: string;
  /** optional, max 30, digits/spaces/+()- only */
  phone?: string | null;
  /** optional, max 120 */
  company?: string | null;
  /** optional: a visible ServiceCategory slug */
  service?: string | null;
  /** required, 10–5000 chars */
  message: string;
  /** Language of the visitor; also selects the language of validation messages. */
  locale?: Locale;
  /** Honeypot. Render as a hidden input and always send "" — a filled value is silently discarded. */
  website?: string;
}

export type ContactResponse = ApiEnvelope<{ message: string }>;

/* ───────────────────────── Revalidation webhook (in) ──────────────────────── */

/** Cache tags the API sends to the frontend revalidate route. */
export type CacheTag =
  | 'site'
  | 'home'
  | 'categories'
  | 'sitemap'
  | 'projects'
  | `category:${string}`
  | `page:${PageKey}`
  | `project:${string}`;

/** Body of POST {FRONTEND_REVALIDATE_URL} (header X-Revalidate-Secret). */
export interface RevalidatePayload {
  tags: CacheTag[];
}
