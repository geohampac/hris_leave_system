terraform {
  required_providers {
    docker = {
      source  = "kreuzwerker/docker"
      version = "~> 3.0"
    }
  }
}

provider "docker" {}

resource "docker_network" "hris_net" {
  name = "hris_tf_network"
}

resource "docker_container" "hris_web" {
  name  = "hris-tf-app"
  image = "php:8.2-apache"
  networks_advanced {
    name = docker_network.hris_net.name
  }
  ports {
    internal = 80
    external = 8080
  }
}
