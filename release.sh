#!/bin/bash

# How to use: ./release.sh 1.3.0
VERSION=$1

if [ -z "$VERSION" ]; then
  echo "Usage: ./release.sh 1.3.0"
  exit 1
fi

# Build assets
cd js && npm run build && cd ..

# Update versions
sed -i "s/\"version\": \".*\"/\"version\": \"$VERSION\"/" composer.json
sed -i "s/\"version\": \".*\"/\"version\": \"$VERSION\"/" js/package.json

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
