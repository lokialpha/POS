function readPackage(pkg) {
  if (pkg.scripts?.development === "mix") {
    pkg.dependencies = {};
    pkg.devDependencies = {};
    pkg.optionalDependencies = {};
  }

  return pkg;
}

module.exports = {
  hooks: {
    readPackage,
  },
};
