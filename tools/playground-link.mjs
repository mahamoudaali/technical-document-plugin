#!/usr/bin/env node
/**
 * Prints a Playground link for a branch, tag or commit: node tools/playground-link.mjs demo/blueprint.json [ref]
 * The committed blueprints install one fixed commit, so a link always shows reviewed code. Update that commit at each release.
 * This puts another ref into a copy inside the link itself.
 */
import { readFileSync } from 'node:fs';
const [ file = 'blueprint.json', ref ] = process.argv.slice( 2 );
const blueprint = JSON.parse( readFileSync( file, 'utf8' ), ( key, value ) => ( ref && value?.resource === 'git:directory' ? { ...value, ref, refType: /^[0-9a-f]{40}$/.test( ref ) ? 'commit' : 'branch' } : value ) );
console.log( 'https://playground.wordpress.net/#' + Buffer.from( JSON.stringify( blueprint ) ).toString( 'base64' ) );
