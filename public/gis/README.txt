Project_MDRR | Sogod, Southern Leyte

Open Project_MDRR.qgz in QGIS Desktop. Keep sogod_barangays.geojson beside
the project because the project uses a relative path. The 45 named barangay
features were exported as GeoJSON in WGS 84 (EPSG:4326), UTF-8, then re-opened
to verify the geometry, names and PSGC codes. The area_ha values are computed
from the polygons in UTM 51N and are approximate.

Boundary source: NAMRIA and PSA through the UN OCHA Philippines Common
Operational Dataset, distributed through Philippines PSGC Shapefiles.
This derivative filters the detailed boundary dataset to Sogod and retains
barangay names and PSGC codes.

https://data.humdata.org/dataset/cod-ab-phl
https://github.com/faeldon/philippines-psgc-shapefiles#sources
https://creativecommons.org/licenses/by/3.0/igo/

The QGIS project contains the barangay boundary layer. The live Command
Center draws it over a basemap credited to OpenStreetMap contributors.
https://www.openstreetmap.org/copyright
