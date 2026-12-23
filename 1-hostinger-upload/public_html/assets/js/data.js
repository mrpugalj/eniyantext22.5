/* ==========================================================================
   ENIYAN TEX MART — all editable site content lives in this one file.
   Edit, save, re-upload. No code changes are needed anywhere else.
   ========================================================================== */
window.ETM = {
  SETTINGS: {
    name: "Eniyan Tex Mart",
    nameTamil: "இனியன் டெக்ஸ் மார்ட்",
    tagline: "Style · Quality · Value",
    promise: "Your Fashion · Your Choice · Our Priority",
    city: "Rasipuram",

    phone: "+91 95970 23901",
    whatsapp: "919597023901",            /* WhatsApp order number — digits only, with country code */
    email: "eniyantexmart@gmail.com",
    address: "48C, TVS Street, Rasipuram, Namakkal District, Tamil Nadu 637408",
    hours: "",                           /* e.g. "Mon–Sun · 9:30 AM – 9:30 PM" (hidden while empty) */
    instagram: "https://www.instagram.com/eniyantexmart",
    instagramHandle: "@eniyantexmart",
    facebook: "https://www.facebook.com/share/1FDEHoain4/",
    mapQuery: "48C TVS Street, Rasipuram, Tamil Nadu 637408",

    /* Optional: URL that accepts a JSON POST (Formspree, Make, Zapier, Google Apps Script…). */
    enquiryEndpoint: "",

    announcements: [
      "365 days deals — everything on discount",
      "Textile · Readymade · Cosmetic · Home Appliances",
      "Order on WhatsApp +91 95970 23901"
    ],

    heroSlides: [
      { code: "ET-005", eyebrow: "Wedding Silks",    chips: ["Gold buttas", "Rich pallu"] },
      { code: "ET-001", eyebrow: "Silk Sarees",      chips: ["Zari border", "Kanchi style"] },
      { code: "ET-019", eyebrow: "Festive Edit",     chips: ["Pleated drape", "Contrast border"] },
      { code: "ET-004", eyebrow: "Traditional",      chips: ["Gold border", "Classic weave"] },
      { code: "ET-006", eyebrow: "Fancy Sarees",     chips: ["Brocade body", "Occasion wear"] },
      { code: "ET-011", eyebrow: "Soft Silk",        chips: ["Light drape", "Gentle sheen"] }
    ],

    festival: {
      eyebrow: "Festive season",
      title: "Get ready for",
      highlight: "Pongal 2027",
      text: "Fresh silks, soft silks and traditional wear for the festival. Visit the Rasipuram showroom or reserve a piece on WhatsApp.",
      endsAt: "2027-01-14T06:00:00+05:30",
      endLabel: "Countdown to Thai Pongal",
      img: "saree-08.jpg",
      cta: "Shop festive picks",
      link: "products.html?occ=festive"
    },

    /* Eniyan Customer Card (from the printed card) */
    member: {
      title: "Eniyan Customer Card",
      text: "Ask for your free customer card at the billing counter and enjoy member benefits on every visit.",
      benefits: [
        ["percent", "Special discounts"],
        ["star",    "Exclusive offers"],
        ["bagStar", "Early access to new arrivals"],
        ["cake",    "Birthday specials"]
      ],
      terms: [
        "This card is issued for our valued customers.",
        "Exclusive offers and discounts apply on selected products.",
        "Card is non-transferable.",
        "Eniyan Tex Mart reserves the right to modify offers & benefits."
      ]
    },
    perPage: 12
  },

  /* ---- REELS / VIDEOS ----
     Paste links to individual Instagram reels or Facebook videos — they play inside the site.
       { url: "https://www.instagram.com/reel/ABC123xyz/", title: "New silk arrivals", poster: "saree-34.jpg" }
       { url: "https://www.facebook.com/eniyantexmart/videos/1234567890/", title: "Showroom tour", poster: "storefront.jpg" }
     Or upload an MP4 to assets/video/ and use  { src: "assets/video/showroom.mp4", title: "…", poster: "…" }
     While a card has no url/src, it opens the Instagram / Facebook profile instead. */
  VIDEOS: [
    { url: "", title: "New silk arrivals",       poster: "saree-34.jpg", platform: "instagram" },
    { url: "", title: "Wedding silk collection", poster: "saree-70.jpg", platform: "instagram" },
    { url: "", title: "Inside our showroom",     poster: "storefront.jpg", platform: "facebook" },
    { url: "", title: "Festive colours",         poster: "saree-42.jpg", platform: "instagram" }
  ],

  /* "Our Premium Range" — the four sections printed on the customer card */
  RANGE: [
    { slug: "textile",   name: "Textile",         sub: "Silk, soft silk & fancy sarees", icon: "saree",     link: "products.html?dept=textile" },
    { slug: "readymade", name: "Readymade",       sub: "Men's, women's & kids wear",    icon: "shirt",     link: "products.html?dept=readymade" },
    { slug: "cosmetic",  name: "Cosmetic",        sub: "Beauty & personal care",        icon: "cosmetic",  link: "products.html?dept=cosmetic" },
    { slug: "appliance", name: "Home Appliances", sub: "For every home",                icon: "appliance", link: "products.html?dept=appliance" }
  ],

  DEPARTMENTS: [
    { slug: "textile",   name: "Textile",          sub: "Silk, soft silk, wedding & fancy sarees", icon: "saree",     img: "saree-56.jpg" },
    { slug: "readymade", name: "Readymade",        sub: "Men's, women's and kids wear",            icon: "shirt",     img: "" },
    { slug: "cosmetic",  name: "Cosmetic",         sub: "Beauty and personal care",                icon: "cosmetic",  img: "" },
    { slug: "appliance", name: "Home Appliances",  sub: "Appliances for every home",              icon: "appliance", img: "" }
  ],

  /* Categories (each belongs to a department). `img` is optional. */
  CATEGORIES: [
    { slug: "silk-sarees",        dept: "textile",   name: "Silk Sarees",        sub: "Rich, traditional weaves",  img: "saree-11.jpg" },
    { slug: "soft-silk-sarees",   dept: "textile",   name: "Soft Silk Sarees",   sub: "Gentle drape and sheen",    img: "saree-62.jpg" },
    { slug: "wedding-silks",      dept: "textile",   name: "Wedding Silks",      sub: "Bridal and muhurtham",      img: "saree-70.jpg" },
    { slug: "fancy-sarees",       dept: "textile",   name: "Fancy Sarees",       sub: "Occasion and party wear",   img: "saree-54.jpg" },
    { slug: "traditional-sarees", dept: "textile",   name: "Traditional Sarees", sub: "Classic temple borders",    img: "saree-66.jpg" },
    { slug: "cotton-sarees",      dept: "textile",   name: "Cotton & Printed",   sub: "Light, everyday comfort",   img: "saree-53.jpg" },
    { slug: "mens-wear",          dept: "readymade", name: "Men's Wear",         sub: "Shirts, dhotis, festive",   img: "" },
    { slug: "womens-wear",        dept: "readymade", name: "Women's Wear",       sub: "Kurtis, nightwear, more",   img: "" },
    { slug: "kids-wear",          dept: "readymade", name: "Kids Wear",          sub: "Festive and daily",         img: "" },
    { slug: "cosmetics",          dept: "cosmetic",  name: "Cosmetics",          sub: "Beauty and personal care",  img: "" },
    { slug: "home-appliances",    dept: "appliance", name: "Home Appliances",    sub: "For the kitchen and home",  img: "" }
  ],

  /* Occasions — used for "Shop by occasion" and the shop filter */
  OCCASIONS: [
    { slug: "wedding", name: "Wedding & muhurtham", sub: "Rich silks with zari", img: "saree-25.jpg" },
    { slug: "festive", name: "Festivals & poojas",  sub: "Bright, auspicious colours", img: "saree-13.jpg" },
    { slug: "gifting", name: "Gifting",             sub: "Pieces that feel special", img: "saree-02.jpg" },
    { slug: "daily",   name: "Daily & office wear", sub: "Easy, light drapes", img: "saree-44.jpg" }
  ],

  /* ----- PRODUCTS -----
     price: null = "Price on enquiry" (or a number in rupees).  stock: "in" | "out" | "ask".
     isNew: true shows it in New Arrivals.  featured: true shows it on the homepage.
     Product names below describe the photo; rename them to match your real stock. */
  PRODUCTS: [
    { code: "ET-001", name: "Pink & Turquoise Zari Saree", cat: "silk-sarees", colour: "Pink & Turquoise", design: "Zari border", img: "saree-11.jpg", occ: ["festive","gifting"], featured: true },
    { code: "ET-002", name: "Red & Pink Saree with Purple Border", cat: "silk-sarees", colour: "Red & Pink", design: "Contrast border", img: "saree-35.jpg", occ: ["wedding","festive"], featured: true },
    { code: "ET-003", name: "Peach Saree with Pink Zari Border", cat: "soft-silk-sarees", colour: "Peach & Pink", design: "Zari border", img: "saree-26.jpg", occ: ["gifting","festive"], featured: true },
    { code: "ET-004", name: "Mustard Saree with Gold Border", cat: "traditional-sarees", colour: "Mustard", design: "Gold border", img: "saree-51.jpg", occ: ["festive","wedding"], featured: true },
    { code: "ET-005", name: "Maroon Saree with Gold Buttas", cat: "wedding-silks", colour: "Maroon", design: "Gold buttas", img: "saree-70.jpg", occ: ["wedding"], featured: true },
    { code: "ET-006", name: "Purple Brocade Saree with Zari Border", cat: "fancy-sarees", colour: "Purple", design: "Brocade", img: "saree-31.jpg", occ: ["festive"], featured: true },
    { code: "ET-007", name: "Mustard Saree with Purple Border", cat: "soft-silk-sarees", colour: "Mustard & Purple", design: "Contrast border", img: "saree-32.jpg", occ: ["festive","daily"], featured: true },
    { code: "ET-008", name: "Red Saree with Wide Gold Border", cat: "wedding-silks", colour: "Red", design: "Wide gold border", img: "saree-15.jpg", occ: ["wedding"], featured: true },
    { code: "ET-009", name: "Pink Saree with Gold Buttas", cat: "soft-silk-sarees", colour: "Pink", design: "Gold buttas", img: "saree-02.jpg", occ: ["gifting"] },
    { code: "ET-010", name: "Yellow Saree with Teal Border", cat: "cotton-sarees", colour: "Yellow", design: "Teal border", img: "saree-53.jpg", occ: ["daily","festive"] },
    { code: "ET-011", name: "Pink & Gold Soft Silk Saree", cat: "soft-silk-sarees", colour: "Pink & Gold", design: "Butta body", img: "saree-62.jpg", occ: ["gifting","festive"] },
    { code: "ET-012", name: "Maroon Brocade Saree with Wide Border", cat: "wedding-silks", colour: "Maroon", design: "Brocade", img: "saree-20.jpg", occ: ["wedding"] },
    { code: "ET-013", name: "Red Saree with Gold Border Stripes", cat: "traditional-sarees", colour: "Red", design: "Border stripes", img: "saree-07.jpg", occ: ["wedding","festive"] },
    { code: "ET-014", name: "Deep Purple Saree with Zari Border", cat: "silk-sarees", colour: "Deep Purple", design: "Zari border", img: "saree-01.jpg", occ: ["festive"] },
    { code: "ET-015", name: "Sage & Gold Saree", cat: "soft-silk-sarees", colour: "Sage & Gold", design: "Jacquard body", img: "saree-63.jpg", occ: ["daily","gifting"] },
    { code: "ET-016", name: "Bottle Green Saree with Gold Border", cat: "traditional-sarees", colour: "Bottle Green", design: "Temple border", img: "saree-66.jpg", occ: ["festive","wedding"] },
    { code: "ET-017", name: "Orange Saree with Blue Border", cat: "cotton-sarees", colour: "Orange & Blue", design: "Printed body", img: "saree-71.jpg", occ: ["daily"] },
    { code: "ET-018", name: "Pink Checked Saree with Light Border", cat: "soft-silk-sarees", colour: "Pink", design: "Checks", img: "saree-04.jpg", occ: ["daily","gifting"] },
    { code: "ET-019", name: "Orange & Green Pleated Silk Saree", cat: "silk-sarees", colour: "Orange & Green", design: "Contrast border", img: "saree-34.jpg", occ: ["festive"], isNew: true },
    { code: "ET-020", name: "Purple & Gold Brocade Saree", cat: "fancy-sarees", colour: "Purple & Gold", design: "Brocade", img: "saree-39.jpg", occ: ["festive","wedding"], isNew: true },
    { code: "ET-021", name: "Magenta Floral Brocade Saree", cat: "fancy-sarees", colour: "Magenta", design: "Floral brocade", img: "saree-40.jpg", occ: ["festive"], isNew: true },
    { code: "ET-022", name: "Purple Saree with Zari Pallu", cat: "silk-sarees", colour: "Purple", design: "Zari pallu", img: "saree-43.jpg", occ: ["wedding"], isNew: true },
    { code: "ET-023", name: "Sky Blue & Beige Soft Silk Saree", cat: "soft-silk-sarees", colour: "Sky Blue & Beige", design: "Self weave", img: "saree-44.jpg", occ: ["daily"], isNew: true },
    { code: "ET-024", name: "Wine Saree with Gold Checks", cat: "wedding-silks", colour: "Wine", design: "Gold checks", img: "saree-45.jpg", occ: ["wedding"], isNew: true },
    { code: "ET-025", name: "Red Pleated Silk Saree with Zari", cat: "silk-sarees", colour: "Red", design: "Zari stripes", img: "saree-49.jpg", occ: ["wedding","festive"], isNew: true },
    { code: "ET-026", name: "Orange Saree with Violet Border", cat: "silk-sarees", colour: "Orange & Violet", design: "Contrast border", img: "saree-52.jpg", occ: ["festive"], isNew: true },
    { code: "ET-027", name: "Yellow & Lavender Brocade Saree", cat: "fancy-sarees", colour: "Yellow & Lavender", design: "Brocade", img: "saree-54.jpg", occ: ["festive","gifting"] },
    { code: "ET-028", name: "Red & Green Butta Saree", cat: "traditional-sarees", colour: "Red & Green", design: "Gold buttas", img: "saree-55.jpg", occ: ["festive"] },
    { code: "ET-029", name: "Red & Purple Brocade Saree", cat: "silk-sarees", colour: "Red & Purple", design: "Brocade", img: "saree-56.jpg", occ: ["wedding","festive"] },
    { code: "ET-030", name: "Wine Geometric Weave Saree", cat: "fancy-sarees", colour: "Wine", design: "Geometric weave", img: "saree-58.jpg", occ: ["gifting"] },
    { code: "ET-031", name: "Ivory & Pink Pleated Saree", cat: "soft-silk-sarees", colour: "Ivory & Pink", design: "Contrast pallu", img: "saree-60.jpg", occ: ["daily","gifting"] },
    { code: "ET-032", name: "Coral & Green Saree with Gold Border", cat: "traditional-sarees", colour: "Coral & Green", design: "Gold border", img: "saree-13.jpg", occ: ["festive"] },
    { code: "ET-033", name: "Wine Saree with Silver Zari", cat: "silk-sarees", colour: "Wine & Silver", design: "Silver zari", img: "saree-14.jpg", occ: ["festive","gifting"] },
    { code: "ET-034", name: "Wine Saree with Gold Grid Border", cat: "wedding-silks", colour: "Wine & Gold", design: "Grid border", img: "saree-25.jpg", occ: ["wedding"] },
    { code: "ET-035", name: "Lavender & Purple Brocade Saree", cat: "fancy-sarees", colour: "Lavender & Purple", design: "Brocade", img: "saree-10.jpg", occ: ["festive"] },
    { code: "ET-036", name: "Red & Green Pooja Saree", cat: "traditional-sarees", colour: "Red & Green", design: "Temple border", img: "saree-08.jpg", occ: ["festive"] }
  ],

  /* Gallery: { img, title, section } — section is one of GALLERY_SECTIONS */
  GALLERY_SECTIONS: ["Showroom", "Silk sarees", "Traditional & wedding", "Festive colours"],
  GALLERY: [
    { img: "storefront.jpg", title: "Our showroom, Rasipuram", section: "Showroom" },
    { img: "storefront-day.jpg", title: "48C TVS Street, Rasipuram", section: "Showroom" },
    { img: "saree-36.jpg", title: "Stacked silk sarees", section: "Silk sarees" },
    { img: "saree-29.jpg", title: "Pastel silk collection", section: "Silk sarees" },
    { img: "saree-42.jpg", title: "Colour story", section: "Festive colours" },
    { img: "saree-33.jpg", title: "Magenta brocade", section: "Traditional & wedding" },
    { img: "saree-24.jpg", title: "Silk · Cotton · Tissue", section: "Silk sarees" },
    { img: "saree-38.jpg", title: "Wine with zari border", section: "Traditional & wedding" },
    { img: "saree-28.jpg", title: "Maroon checks", section: "Traditional & wedding" },
    { img: "saree-21.jpg", title: "Red & cream", section: "Festive colours" },
    { img: "saree-03.jpg", title: "Ivory & purple", section: "Silk sarees" },
    { img: "saree-09.jpg", title: "Silver tissue", section: "Silk sarees" },
    { img: "saree-12.jpg", title: "Rose pink drape", section: "Silk sarees" },
    { img: "saree-05.jpg", title: "Coral checks", section: "Festive colours" },
    { img: "saree-25.jpg", title: "Wine & gold", section: "Traditional & wedding" },
    { img: "saree-34.jpg", title: "Pleated orange & green", section: "Festive colours" },
    { img: "saree-70.jpg", title: "Maroon with gold buttas", section: "Traditional & wedding" }
  ]
};
