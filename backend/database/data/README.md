# CHACHA location reference data

- `countries.json` contains ISO alpha-2 country and territory codes with names and primary currency codes/symbols, sourced from the MIT-licensed Annexare Countries dataset (https://github.com/annexare/Countries).
- `world-cities-*.csv` contains GeoNames-derived major populated places (more than 15,000 inhabitants) plus capitals and seats of government, distributed by the datasets/world-cities project.
- City source: https://github.com/datasets/world-cities
- Country and currency source: https://github.com/annexare/Countries (MIT licence)
- The world-cities dataset documents GeoNames as its source and CC BY 4.0 licensing. The GeoNames gazetteer is available under CC BY 4.0. Keep this attribution when redistributing the city data.
- This is a practical global major-city reference set, not a list of every village, hamlet, neighbourhood or postal locality. The source also includes some districts as separate place records (about 2,400 globally), so a later pass should deduplicate these and import a broader cities500/cities1000 or full GeoNames populated-place dataset for exhaustive local coverage.
