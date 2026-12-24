#!/usr/bin/env python3
"""
Göl Mahal sürümünü Sahra eklentisinden üretir.

Göl Mahal ayrı bir sitede (golmahaldavet.com) çalışıyor, o yüzden iç
adlar (sınıflar, tablolar, seçenekler, adresler) Sahra'yla aynı kalıyor:
yalnızca misafirin ve yöneticinin GÖRDÜĞÜ adlar değişiyor. Kod ayrı bir
kopya olarak tutulmuyor — Sahra'ya gelen her düzeltme bu betik yeniden
koşulunca Göl Mahal'e de geçiyor.

Farklar:
  - görünen ad "Göl Mahal" (eklenti adı, panel, giriş, imza, rol adı)
  - tek marka: Göl Mahal, Instagram @golmahaldavet
  - açılış videosu yok (Sahra'nın logosu ve telefonu var)

Her değiştirme kaynakta TAM OLARAK beklenen sayıda geçmek zorunda; Sahra
tarafında metin değişip eşleşme kaybolursa betik sessizce eski adı
bırakmıyor, yüksek sesle düşüyor.

Kullanım:  python3 wordpress/golmahal-uret.py [çıktı_dizini]
"""

import pathlib
import re
import shutil
import sys
import zipfile

KOK = pathlib.Path(__file__).resolve().parent
KAYNAK = KOK / "sahra-davetiye"
AD = "golmahal-davetiye"
INSTAGRAM = "https://www.instagram.com/golmahaldavet"
ETIKET = "@golmahaldavet"


def hata(mesaj):
    sys.exit("HATA: " + mesaj)


def degistir(dosya, eski, yeni, adet=1, regex=False):
    metin = dosya.read_text(encoding="utf-8")
    bulunan = len(re.findall(eski, metin, flags=re.S)) if regex else metin.count(eski)
    if bulunan != adet:
        hata(f"{dosya.relative_to(HEDEF)}: '{eski[:60]}' {adet} kez beklendi, {bulunan} bulundu")
    metin = re.sub(eski, yeni, metin, flags=re.S) if regex else metin.replace(eski, yeni)
    dosya.write_text(metin, encoding="utf-8")


cikti = pathlib.Path(sys.argv[1]) if len(sys.argv) > 1 else KOK / "dist"
cikti.mkdir(parents=True, exist_ok=True)
HEDEF = cikti / AD
if HEDEF.exists():
    shutil.rmtree(HEDEF)
shutil.copytree(KAYNAK, HEDEF)

ana = HEDEF / "golmahal-davetiye.php"
(HEDEF / "sahra-davetiye.php").rename(ana)
surum = re.search(r"define\( 'SAHRA_VERSION', '([^']+)' \)", ana.read_text(encoding="utf-8")).group(1)

# ── eklenti başlığı
degistir(ana, " * Plugin Name:       Sahra Davetiye", " * Plugin Name:       Göl Mahal Davetiye")
degistir(ana, r" \* Plugin URI:[^\n]*\n", "", regex=True)
degistir(ana, r" \* Description:[^\n]*", " * Description:       Perde açılışı ve balmumu mühür girişiyle açılan, panelden yönetilen dijital düğün davetiyesi.", regex=True)
degistir(ana, " * Author:            Sahra Davetiye", " * Author:            Göl Mahal")

# ── görünen adlar
for yol, adet in {
    "includes/class-sahra-admin.php": 5,
    "templates/admin-header.php": 1,
    "templates/admin-managers.php": 2,
    "templates/admin-users.php": 1,
    "templates/login.php": 2,
    "includes/storage/class-sahra-storage-drive.php": 1,
}.items():
    degistir(HEDEF / yol, "Sahra Davetiye", "Göl Mahal Davetiye", adet)

degistir(HEDEF / "includes/class-sahra-roles.php", "'Sahra İşletme Yöneticisi'", "'Göl Mahal İşletme Yöneticisi'")
degistir(HEDEF / "templates/admin-managers.php", 'placeholder="Sahra İşletme"', 'placeholder="Göl Mahal İşletme"')

davet = HEDEF / "templates/invitation.php"
degistir(davet, "Bu eşsiz dijital deneyim, Sahra Davet tarafından çiftimize armağan edilmiştir.",
         "Bu eşsiz dijital deneyim, Göl Mahal tarafından çiftimize armağan edilmiştir.")
degistir(davet, ": 'Sahra Davet' );", ": 'Göl Mahal' );")

isletme = HEDEF / "templates/admin-business.php"
degistir(isletme, 'placeholder="@sahradavet"', f'placeholder="{ETIKET}"')
degistir(isletme, 'placeholder="https://instagram.com/sahradavet"', f'placeholder="{INSTAGRAM}"')

# ── tek marka: Göl Mahal
#
# Anahtar 'sahra' olarak kalıyor: görünmüyor ve brand_key() tanınmayan her
# değeri ona düşürüyor. Böylece "grand" adlı bir salon bile Göl Mahal sayılır.
ayar = HEDEF / "includes/class-sahra-settings.php"
degistir(
    ayar,
    r"(public static function brands\(\) \{\n\t\treturn array\(\n).*?(\n\t\t\);\n\t\})",
    r"\1\t\t\t'sahra' => array(\n"
    r"\t\t\t\t'label'               => 'Göl Mahal',\n"
    r"\t\t\t\t'venueName'           => 'Göl Mahal',\n"
    f"\t\t\t\t'venueInstagram'      => '{INSTAGRAM}',\n"
    f"\t\t\t\t'venueInstagramLabel' => '{ETIKET}',\n"
    r"\t\t\t),\2",
    regex=True,
)
# İşletmenin genel hesabı da baştan dolu gelsin (yönetici yine değiştirebilir).
degistir(
    ayar,
    "array( 'instagram' => '', 'instagramLabel' => '', 'wishesTitle' => '', 'wishesSubtitle' => '' )",
    f"array( 'instagram' => '{INSTAGRAM}', 'instagramLabel' => '{ETIKET}', 'wishesTitle' => '', 'wishesSubtitle' => '' )",
)

# ── açılış videosu yok
#
# Videoda Sahra'nın logosu ve telefonu var. Kutu çizilmeyince sahra.js
# acilisVideosu() hiçbir şey yapmadan dönüyor ve perde olduğu gibi açılıyor.
degistir(
    davet,
    r"<\?php\n/\*\n \* Açılış videosu.*?\*/\n\?>\n<div class=\"intro\".*?</div>\n\n",
    "",
    regex=True,
)
shutil.rmtree(HEDEF / "assets/video")

# ── kurulum kılavuzu
kilavuz = HEDEF / "README-KURULUM.md"
kilavuz.write_text(
    # Yükleme klasörü (uploads/sahra-davetiye) koddaki iç ad: o değişmiyor.
    re.sub(r"(?<!uploads/)sahra-davetiye", AD,
           kilavuz.read_text(encoding="utf-8").replace("Sahra Davetiye", "Göl Mahal Davetiye")),
    encoding="utf-8",
)

# ── denetim: görünen yerde Sahra kalmadı mı?
#
# Tanımlayıcılar (Sahra_Fields, SAHRA_DIR, sahra-davetiye metin alanı,
# sahra[...] form adları, sahra.css) ve yorum satırları görünmüyor.
kalan = []
for dosya in HEDEF.rglob("*"):
    if dosya.suffix not in {".php", ".js", ".css"} or "vendor" in dosya.parts:
        continue
    for no, satir in enumerate(dosya.read_text(encoding="utf-8").splitlines(), 1):
        if re.match(r"\s*(\*|/\*|//|#)", satir) or (dosya.suffix == ".css" and no < 10):
            continue
        # İç marka çıkarımı: 'grand' adlı salonu marka anahtarına çeviriyor,
        # tek markada brand_key() onu da Göl Mahal'e düşürüyor.
        if "strpos( $ad, 'grand' )" in satir:
            continue
        temiz = re.sub(r"Sahra_\w+|SAHRA_\w+|Sahra[A-Z]\w*|sahra[\w\-\[\]\.]*", "", satir)
        if re.search(r"sahra|grand", temiz, flags=re.I):
            kalan.append(f"{dosya.relative_to(HEDEF)}:{no}: {satir.strip()[:120]}")
if kalan:
    hata("görünen yerde Sahra/Grand kaldı:\n  " + "\n  ".join(kalan))
if "intro" in davet.read_text(encoding="utf-8").split("<?php /* ─────")[0].split("grain")[-1]:
    hata("açılış videosu kutusu hâlâ şablonda")

# ── zip: WordPress'in beklediği gibi tek klasör
zip_yolu = cikti / f"{AD}-{surum}.zip"
zip_yolu.unlink(missing_ok=True)
with zipfile.ZipFile(zip_yolu, "w", zipfile.ZIP_DEFLATED) as z:
    for dosya in sorted(HEDEF.rglob("*")):
        z.write(dosya, pathlib.Path(AD) / dosya.relative_to(HEDEF))

print(f"{zip_yolu}  ({zip_yolu.stat().st_size // 1024} KB, sürüm {surum})")
