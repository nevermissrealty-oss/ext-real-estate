export const brokers = [
    'busselrealty.com', 'cbre.com', 'jll.com', 'cushmanwakefield.com', 'colliers.com', 'newmark.com',
    'lee-associates.com', 'kbcadvisors.com', 'hellerindustrial.com', 'greekdevelopment.com', 'centerpoint.com',
    'prologis.com',
];
export const providerDomains = [...brokers, 'crexi.com', 'commercialsearch.com', 'loopnet.com'];
export const providerHosts = providerDomains.flatMap(domain => [domain, `www.${domain}`]);
export const photoHosts = ['images.loopnet.com', 'images1.loopnet.com', 'images2.loopnet.com',
    'images3.loopnet.com', 'images4.loopnet.com'];
export const publicPath = path =>
    !/(?:^|\/)(?:login|sign-in|signin|sign-up|signup|accounts?|contacts?|people|professionals|agents?|brokers?|privacy)(?:\/|$)/i
        .test(decodeURIComponent(path));
