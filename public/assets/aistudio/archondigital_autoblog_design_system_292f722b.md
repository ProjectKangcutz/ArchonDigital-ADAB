---
name: "ArchonDigital AutoBlog — Cinematic Tech Precision"
description: "Sistem desain antarmuka admin WordPress untuk ArchonDigital AutoBlog yang memadukan presisi teknis modern, keterbacaan tinggi, dan integrasi natif WordPress Admin."
---

## Overview

ArchonDigital AutoBlog adalah plugin WordPress bertenaga AI untuk pembuatan artikel, riset web opsional, alur kerja penerbitan, dan kecerdasan SEO. Sistem desain ini mengusung arah **Cinematic Tech Precision** yang dirancang khusus agar terasa natif di dalam **WordPress Admin Dashboard** tanpa terasa kaku atau ketinggalan zaman.

Target pengguna mencakup pemula WordPress, blogger, pemilik UMKM, hingga administrator situs profesional dan tim SEO. Oleh karena itu, antarmuka menggunakan mode terang yang bersih (`#F3F6FA` dan `#FFFFFF`) untuk kenyamanan kerja harian, dengan penggunaan Deep Navy (`#000E20`), Primary Navy (`#10243B`), dan aksen Electric Cyan (`#29D5E8`) secara terukur untuk identitas merek, penanda fokus, dan hierarki informasi.

### Do's and Don'ts

- **Do:** Gunakan permukaan terang (`#F3F6FA` untuk latar admin, `#FFFFFF` untuk kartu dan tabel) agar selaras dengan lingkungan WordPress Admin.
- **Do:** Gunakan `JetBrains Mono` hanya untuk nilai teknis seperti skor numerik, ID pekerjaan, kode status, kuota aktivasi, dan metrik `tabular-nums`.
- **Do:** Sajikan semua salinan antarmuka dalam bahasa Indonesia yang jelas, ramah pemula, dan bebas jargon teknis berlebihan, sambil mempertahankan nama produk **ArchonDigital AutoBlog**.
- **Do:** Terapkan *progressive disclosure* untuk pengaturan lanjutan dan dialog konfirmasi sebelum tindakan berisiko.
- **Don't:** Jangan gunakan gradien berlebihan, efek neon, *glassmorphism*, atau `backdrop-blur`.
- **Don't:** Jangan tampilkan kunci API penuh setelah disimpan, jangan menyiratkan publikasi otomatis aktif secara default, dan jangan mencampur kontrol lisensi Global Freemius dengan kanal Indonesia WooCommerce.

## Colors

Palet warna berakar pada identitas **ArchonDigital AutoBlog** dengan kontras tinggi dan warna semantik yang tegas untuk status alur kerja AI, penerbitan, dan SEO.

- **Deep Navy (`#000E20`) & Primary Navy (`#10243B`):** Digunakan untuk identitas merek, tombol aksi utama, bilah samping WordPress, dan penekanan kartu ringkasan penting.
- **Electric Cyan (`#29D5E8`):** Aksen presisi untuk indikator aktif, batas fokus, dan sorotan status cerdas—digunakan hemat agar tidak melelahkan mata.
- **Light Surface (`#F3F6FA`) & White (`#FFFFFF`):** Lapisan kerja utama admin WordPress dengan batas halus (`#C4C6CD` / `#E0E3E7`) untuk memisahkan struktur tanpa bayangan berat.

```yaml
colors:
  deep-navy: "#000E20"
  primary-navy: "#10243B"
  electric-cyan: "#29D5E8"
  pure-white: "#FFFFFF"
  wp-sidebar: "#1D2327"
  wp-sidebar-active: "#2271B1"
  light:
    primary: "#000E20"
    on-primary: "#FFFFFF"
    primary-container: "#10243B"
    on-primary-container: "#D3E4FF"
    secondary: "#006973"
    on-secondary: "#FFFFFF"
    secondary-container: "#CEF8FF"
    on-secondary-container: "#00363C"
    surface: "#F3F6FA"
    surface-container-lowest: "#FFFFFF"
    surface-container-low: "#EEF1F5"
    surface-container: "#E5E8EC"
    surface-container-high: "#E0E3E7"
    on-surface: "#181C1F"
    on-surface-variant: "#44474D"
    outline: "#6E7178"
    outline-variant: "#C4C6CD"
    error: "#BA1A1A"
    on-error: "#FFFFFF"
    error-container: "#FFDAD6"
    on-error-container: "#93000A"
    success: "#006D30"
    on-success: "#FFFFFF"
    success-container: "#C5FFCA"
    on-success-container: "#00210A"
    warning: "#9B4500"
    on-warning: "#FFFFFF"
    warning-container: "#FFDBCA"
    on-warning-container: "#331200"
    info: "#006398"
    on-info: "#FFFFFF"
    info-container: "#CCE5FF"
    on-info-container: "#001D31"
```

## Typography

Hierarki tipografi memadukan **Manrope** untuk judul yang tegas dan modern, **Inter** untuk keterbacaan antarmuka dan formulir yang padat informasi, serta **JetBrains Mono** khusus untuk nilai teknis, kode diagnostik, dan angka metrik.

```yaml
typography:
  display-lg:
    fontFamily: "Manrope"
    fontSize: 36px
    fontWeight: 700
    lineHeight: 44px
    letterSpacing: -0.5px
  display-lg-mobile:
    fontFamily: "Manrope"
    fontSize: 28px
    fontWeight: 700
    lineHeight: 34px
    letterSpacing: -0.25px
  headline-lg:
    fontFamily: "Manrope"
    fontSize: 24px
    fontWeight: 700
    lineHeight: 32px
    letterSpacing: -0.25px
  headline-md:
    fontFamily: "Manrope"
    fontSize: 20px
    fontWeight: 600
    lineHeight: 28px
    letterSpacing: -0.15px
  title-lg:
    fontFamily: "Manrope"
    fontSize: 16px
    fontWeight: 600
    lineHeight: 24px
    letterSpacing: 0px
  title-md:
    fontFamily: "Inter"
    fontSize: 14px
    fontWeight: 600
    lineHeight: 20px
    letterSpacing: 0px
  body-lg:
    fontFamily: "Inter"
    fontSize: 15px
    fontWeight: 400
    lineHeight: 24px
    letterSpacing: 0px
  body-md:
    fontFamily: "Inter"
    fontSize: 14px
    fontWeight: 400
    lineHeight: 20px
    letterSpacing: 0px
  body-sm:
    fontFamily: "Inter"
    fontSize: 13px
    fontWeight: 400
    lineHeight: 18px
    letterSpacing: 0px
  label-lg:
    fontFamily: "Inter"
    fontSize: 14px
    fontWeight: 600
    lineHeight: 20px
    letterSpacing: 0px
  label-md:
    fontFamily: "Inter"
    fontSize: 12px
    fontWeight: 600
    lineHeight: 16px
    letterSpacing: 0.2px
  label-sm:
    fontFamily: "Inter"
    fontSize: 12px
    fontWeight: 600
    lineHeight: 16px
    letterSpacing: 0.3px
  mono-md:
    fontFamily: "JetBrains Mono"
    fontSize: 13px
    fontWeight: 500
    lineHeight: 18px
    letterSpacing: 0px
  mono-sm:
    fontFamily: "JetBrains Mono"
    fontSize: 12px
    fontWeight: 500
    lineHeight: 16px
    letterSpacing: 0px
```

## Layout & Spacing

Tata letak mengikuti struktur WordPress Admin klasik dengan bilah atas admin (`32px`), bilah navigasi samping kiri (`200px` pada desktop, berubah menjadi laci/menu ringkas pada seluler), dan area kerja utama dengan lebar maksimum `1280px`. Skala jarak berbasis kelipatan `4px` dan `8px` menjaga ritme visual yang rapi di desktop maupun seluler.

```yaml
spacing:
  gutter-xs: 4px
  gutter-sm: 8px
  gutter-md: 16px
  gutter-lg: 24px
  gutter-xl: 32px
  section: 40px
  page-margin: 24px
```

## Elevation & Depth

Hierarki visual dibangun melalui pembedaan permukaan (`#F3F6FA` latar belakang vs `#FFFFFF` kartu) dan garis tepi tipis `1px solid` (`#C4C6CD` / `#E0E3E7`). Bayangan hanya digunakan sangat halus pada dialog modal atau menu tarik-turun (`0 4px 12px rgba(0, 14, 32, 0.08)`), tanpa efek *blur* atau bayangan tebal.

## Shapes

Sudut membulat yang terukur (`6px` hingga `12px`) memberikan kesan modern namun tetap formal dan presisi seperti perangkat lunak produktivitas WordPress.

```yaml
rounded:
  sm: 4px
  DEFAULT: 6px
  md: 8px
  lg: 12px
  full: 9999px
```

## Motion & Micro-interaction

Transisi bersifat cepat, fungsional, dan tidak mengganggu alur kerja penulisan atau peninjauan konten. Tidak ada animasi dekoratif atau berulang tanpa fungsi.

```yaml
motion:
  state-change:
    duration: 120ms
    delay: 0ms
    timingFunction: ease-out
  surface-enter:
    duration: 200ms
    delay: 0ms
    timingFunction: cubic-bezier(0.2, 0, 0, 1)
  surface-exit:
    duration: 150ms
    delay: 0ms
    timingFunction: cubic-bezier(0.3, 0, 1, 1)
```

## Voice & Content Strategy

- **Nada suara:** Profesional, membimbing, jelas, dan menenangkan. Menghindari istilah teknis yang mengintimidasi pemula.
- **Bahasa:** Seluruh label, judul, pesan status, dan tombol menggunakan **Bahasa Indonesia**, sedangkan nama produk **ArchonDigital AutoBlog** dan istilah merek resmi (seperti Tavily, OpenAI, WordPress) tetap dipertahankan.
- **Label tombol:** Selalu gunakan kata kerja yang spesifik (contoh: *"Buat Artikel"*, *"Simpan Pengaturan"*, *"Uji Koneksi"*, *"Jadwalkan Publikasi"*), bukan label ambigu seperti *"Submit"* atau *"OK"*.
- **Format angka & tanggal:** Gunakan format lokal Indonesia yang ringkas (contoh: `19 Des 2026, 09:30 WIB`) dengan `tabular-nums` pada tabel dan statistik.

## Components

Component implementations live as individual HTML sticker sheet files in
`components/`. Each file contains the canonical, styled HTML components with
`<!-- COMPONENT: name -->` comment markers. Read each file before use.

- **Badge** → `@components/badge.html` — `badge-numeric`, `badge-dot`
- **Button** → `@components/button.html` — `button-primary`, `button-icon`, `button-with-icon`
- **Card** → `@components/card.html` — `card-elevated`, `card-action`, `card-interactive`, `card-interactive-2`
- **Input Field** → `@components/input-field.html` — `input-field-text`, `input-field-icon`
- **Table** → `@components/table.html` — `table-standard`, `table-interactive`, `table-selectable`
