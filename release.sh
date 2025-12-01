#!/bin/bash

# How to use: ./release.sh 1.3.0 or ./release.sh zip
VERSION=$1

if [ "$VERSION" = "zip" ]; then
  # Create zip file containing specified files and directories
  zip --exclude="js/dist/*.map" -r flarum-pagination.zip \
    js/dist \
    src \
    admin.js \
    forum.js \
    package.json \
    resources \
    composer.json \
    extend.php \
    LICENSE.md \
    README.md

  echo "Created flarum-pagination.zip successfully!"
  exit 0
fi

if [ -z "$VERSION" ]; then
  echo "Usage: ./release.sh 1.3.0 or ./release.sh zip"
  exit 1
fi

# Build assets
cd js && npm run build && cd ..

# Update versions
sed -i "s/\"version\": \".*\"/\"version\": \"$VERSION\"/" composer.json
sed -i "s/\"version\": \"$VERSION\"/\"version\": \"$VERSION\"/" js/package.json

# Commit and tag
git add .
git commit -m "Release v$VERSION"
git tag "v$VERSION"
git push origin main
git push origin "v$VERSION"

echo "Released v$VERSION successfully!"

# Revert versions back to dev-main
sed -i "s/\"version\": \"$VERSION\"/\"version\": \"dev-main\"/" composer.json
sed -i "s/\"version\": \"$VERSION\"/\"version\": \"dev-main\"/" js/package.json